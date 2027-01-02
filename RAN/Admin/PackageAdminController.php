<?php
/**
 * Core package-mutation, branch tools, and signed-feedback admin controller.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Admin;

use RAN\Admin\Interaction\AdminHttpTransport;
use RAN\Admin\WebhookManagement\Display\WebhookDisplayModel;
use RAN\PackageConnectionEligibility;
use RAN\PackageRepositoryRequestResolver;
use RAN\Settings\PublicRepositoryLookupProfileStore;
use RAN\Secrets\CredentialAuthority;
use InvalidArgumentException;
use LogicException;
use RAN\Dashboard;
use RAN\Deployment\CredentialShapedRef;
use RAN\Deployment\DeploymentCheckFailure;
use RAN\Deployment\DeploymentOutcome;
use RAN\Deployment\DeploymentPolicy;
use RAN\Deployment\DeploymentStorageFailure;
use RAN\Deployment\PackageMutationGuard;
use RAN\Deployment\PackageSourceGate;
use RAN\Internal\AnonymousLookupCooldown;
use RAN\InvalidPackageSubdirectory;
use RAN\Package;
use RAN\PackageFolderMismatch;
use RAN\PackageOperation;
use RAN\PackageOperationService;
use RAN\PackageRepositoryChangeRejected;
use RAN\PackageSource;
use RAN\RepositoryProvider\{GitReferenceSyntax, InvalidProviderCode, ProviderFailure, ProviderRegistry, RepositoryBranchListResult, RepositoryLocator, RepositoryPathInspector, RepositoryReference, UnknownProvider, UnsupportedProviderCapability};
use RAN\Runtime\UnsupportedRuntimeException;
use RAN\Storage\{PackageStorageFailure, PluginRepository, ThemeRepository};
use RAN\UpdaterSupport\V1\PackageDirectory;
use RAN\UpdaterSupport\V1\TargetWorkingCopy;
use RAN\WordPress\WordPressUpdaterLock;
use RuntimeException;
use Throwable;
use WP_Error;

/** @internal Core package-mutation request and signed-feedback owner. */
final class PackageAdminController {

	public const BRANCH_LIST_AJAX_ACTION             = 'ran_booster_list_branches';
	public const BRANCH_LOOKUP_AJAX_ACTION           = 'ran_booster_lookup_branch';
	public const BRANCH_SWITCH_PREFLIGHT_AJAX_ACTION = 'ran_booster_branch_switch_preflight';
	public const BRANCH_NONCE_ACTION                 = 'ran-booster-branch-tools';

	/** @var array<string, array<string, mixed>> Request-scoped no-JS branch lookup/list/switch state keyed by context ("create:plugin", etc.). */
	private static array $branch_field_results = array();

	/** @var array<string, array<string, string>> Request-scoped package form field validation errors keyed by context ("create:plugin", "edit:theme", etc.) and field. */
	private static array $form_field_errors = array();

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
		private ?RepositoryPickerController $repository_picker = null,
		private ?ProviderTabLinks $links = null
	) {
	}

	private function assert_htmx_nonce( string $action, string $query_arg = '_wpnonce' ): void {
		$trigger      = is_string( $_SERVER['HTTP_HX_TRIGGER'] ?? null ) ? trim( (string) $_SERVER['HTTP_HX_TRIGGER'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Exact allowlist comparison against fixed form IDs.
		$error_target = match ( $trigger ) {
			'ran-booster-connect-branch-form'        => 'ran-booster-connect-branch-dialog-error',
			'ran-booster-branch-switch-confirm-form' => 'ran-booster-branch-switch-dialog-error',
			default                                  => 'ran-booster-package-mutation-error',
		};
		\RAN\Admin\Component\NonceField::assert_htmx_nonce(
			$action,
			$query_arg,
			$error_target
		);
	}

	/** Whether this request is an HTMX package-edit save targeting `#ran-booster-package-edit-region`. */
	private static function is_scoped_edit_htmx_request( string $action ): bool {
		return in_array( $action, array( 'edit-plugin', 'edit-theme' ), true )
			&& AdminHttpTransport::is_htmx_request()
			&& 'ran-booster-package-edit-region' === ( $_SERVER['HTTP_HX_TARGET'] ?? null );
	}

	/** Whether this request was submitted from the Direct Branch Switch modal confirmation form. */
	private static function is_branch_switch_dialog_submit(): bool {
		return AdminHttpTransport::is_htmx_request()
			&& 'ran-booster-branch-switch-confirm-form' === ( $_SERVER['HTTP_HX_TRIGGER'] ?? null );
	}

	/** Emit a retargeted HTMX error/warning + conditional lock-owner OOB fragment for non-409/non-field-validation edit failures; otherwise return false. */
	private function fail_scoped_edit_htmx( Dashboard $dashboard, string $action, int $status, ?string $lock_holder = null, ?string $fallback_message = null ): bool {
		if ( ! self::is_scoped_edit_htmx_request( $action ) ) {
			return false;
		}
		$error_target = self::is_branch_switch_dialog_submit()
			? 'ran-booster-branch-switch-dialog-error'
			: 'ran-booster-package-mutation-error';
		$notice       = null;
		foreach ( array_reverse( is_array( $dashboard->messages ) ? $dashboard->messages : array() ) as $entry ) {
			if ( is_array( $entry ) && in_array( $entry['type'] ?? null, array( 'error', 'warning' ), true ) && is_string( $entry['message'] ?? null ) && '' !== trim( $entry['message'] ) ) {
				$notice = $entry;
				break;
			}
		}
		$key      = is_string( $notice['feedback'] ?? null ) && 1 === preg_match( '/\A[a-z0-9_]{1,64}\z/', $notice['feedback'] ) ? $notice['feedback'] : 'package_edit_failed';
		$raw      = null !== $notice ? (string) $notice['message'] : ( $fallback_message ?? __( 'We could not complete that request. Please try again.', 'ran-booster' ) );
		$plain    = null !== $notice ? html_entity_decode( trim( wp_strip_all_tags( $raw ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) : $raw;
		$allowed  = array( 'a' => array( 'href' => true ), 'time' => array( 'datetime' => true, 'data-ran-booster-rate-limit' => true ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- Compact KSES tag allowlist.
		$override = null !== $notice && ( 'warning' === $notice['type'] || str_contains( $raw, '<time' ) )
			? \RAN\Admin\Component\AdminNotice::markup(
				(string) $notice['type'],
				'<p data-ran-booster-ui-notice-primary>' . wp_kses( $raw, $allowed ) . '</p>',
				array( 'id' => $error_target, 'global' => 'ran-booster-package-mutation-error' === $error_target, 'attributes' => array( 'data-ran-booster-admin-mutation-error' => true, 'data-feedback-key' => $key, 'role' => 'warning' === $notice['type'] ? 'status' : 'alert', 'tabindex' => '-1' ) ) // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- Compact notice option map.
			)
			: null;
		$lock_oob = self::lock_owner_oob_markup( $lock_holder, $error_target );

		ob_start();
		\RAN\Admin\Component\NonceField::respond_htmx_error(
			$status,
			$plain,
			$error_target,
			terminate: static function () use ( $override, $lock_oob ): never {
				$body = (string) ob_get_clean();
				echo ( $override ?? $body ) . $lock_oob; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- NonceField, AdminNotice, and views/updater-lock-owner.php escape every dynamic value.
				exit;
			},
			feedback_key: $key,
			message_html: null !== $notice ? $raw : null
		);
	}

	/** Build HTMX OOB markup appending the current refusing lock owner when still held; empty otherwise. */
	private static function lock_owner_oob_markup( ?string $lock_holder, string $error_target = 'ran-booster-package-mutation-error' ): string {
		if ( null === $lock_holder || 1 !== preg_match( WordPressUpdaterLock::OWNER_TOKEN, $lock_holder ) ) {
			return '';
		}
		try {
			$updater_lock_owner = ( new WordPressUpdaterLock() )->recorded_owner();
		} catch ( Throwable ) {
			return '';
		}
		if ( null === $updater_lock_owner || ! hash_equals( $lock_holder, $updater_lock_owner['token'] ) ) {
			return '';
		}
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/updater-lock-owner.php';
		$markup = (string) ob_get_clean();

		return '' === $markup ? '' : '<div hx-swap-oob="afterend:#' . esc_attr( $error_target ) . '">' . $markup . '</div>';
	}

	/**
	 * Build the target-bound WordPress nonce action for an existing-package admin mutation.
	 *
	 * Binds edit, update, unlink, and unlink-delete operations to both the action slug and the
	 * exact target package identifier so a nonce minted for one package cannot be replayed against
	 * another.
	 */
	public static function package_nonce_action( string $action, string $identifier ): string {
		return $action . '|' . $identifier;
	}

	/**
	 * Dispatch and authorize a single-package admin POST mutation (install, edit, update, unlink, or recovery).
	 *
	 * @param array<string, mixed> $request
	 */
	public function manage( Dashboard $dashboard, string $action, array $request, bool $post_request ): bool|string {

		if ( ! $post_request ) {
			return false;
		}
		if ( in_array( $action, array( 'recover-plugin', 'recover-theme' ), true ) ) {
			return $this->recover( $dashboard, $action, $request );
		}
		$is_connect   = in_array( $action, array( 'install-plugin', 'install-theme' ), true )
			&& is_string( $request['connect'] ?? null )
			&& '' !== $request['connect'];
		$capabilities = match ( $action ) {
			'install-plugin' => $is_connect ? array( 'install_plugins', 'update_plugins' ) : array( 'install_plugins' ),
			'install-theme' => $is_connect ? array( 'install_themes', 'update_themes' ) : array( 'install_themes' ),
			'edit-plugin', 'update-plugin', 'unlink-plugin' => array( 'update_plugins' ),
			'edit-theme', 'update-theme', 'unlink-theme' => array( 'update_themes' ),
			'unlink-delete-plugin' => array( 'update_plugins', 'delete_plugins', 'activate_plugins' ),
			'unlink-delete-theme' => array( 'update_themes', 'delete_themes' ),
			default => array(),
		};
		if ( array() === $capabilities ) {
			return false;
		}
		foreach ( array( 'manage_options', ...$capabilities ) as $capability ) {
			if ( ! current_user_can( $capability ) ) {
				wp_die( esc_html__( 'You do not have sufficient permissions to access this page.', 'ran-booster' ) );
			}
		}

		$is_target_action  = ! in_array( $action, array( 'install-plugin', 'install-theme' ), true );
		$identifier_field  = '';
		$target_identifier = '';
		if ( $is_target_action ) {
			$identifier_field  = str_ends_with( $action, '-plugin' ) ? 'file' : 'stylesheet';
			$target_identifier = self::canonical_target_identifier( $request[ $identifier_field ] ?? null );
			if ( '' !== $target_identifier ) {
				$request[ $identifier_field ] = $target_identifier;
			} else {
				unset( $request[ $identifier_field ] );
			}
		}
		$nonce_action = $is_target_action
			? self::package_nonce_action( $action, $target_identifier )
			: $action;

		$this->assert_htmx_nonce( $nonce_action );
		check_admin_referer( $nonce_action );
		if ( in_array( $action, array( 'install-plugin', 'install-theme' ), true ) ) {
			$package_type = 'install-plugin' === $action ? 'plugin' : 'theme';
			PackagePagePresenter::record_install_subdirectory_error( $package_type, null );
			PackagePagePresenter::record_install_lookup_result( $package_type, null );
			self::record_branch_field_result( 'create:' . $package_type, null );
			self::record_form_field_errors( 'create:' . $package_type, array() );
			if ( $this->enabled( $request, 'lookup' )
				|| ( is_string( $request['select_repository'] ?? null ) && '' !== trim( wp_unslash( $request['select_repository'] ) ) ) ) {
				$this->handle_no_js_lookup( $package_type, $request );
				return false;
			}
			if ( $this->handle_no_js_branch_action( 'create', $package_type, $request ) ) {
				return false;
			}
		}
		if ( in_array( $action, array( 'edit-plugin', 'edit-theme' ), true ) ) {
			$package_type = 'edit-plugin' === $action ? 'plugin' : 'theme';
			self::record_branch_field_result( 'edit:' . $package_type, null );
			self::record_form_field_errors( 'edit:' . $package_type, array() );
			if ( AdminHttpTransport::is_htmx_request() && $this->enabled( $request, 'switch_branch' ) ) {
				$this->send_htmx_branch_switch_preflight( $action, $package_type, $target_identifier, $request );
			}
			if ( $this->handle_no_js_branch_action( 'edit', $package_type, $request, $target_identifier ) ) {
				return false;
			}
		}
		// Only a skipped provider re-check, admitted Connect, or verified confirmation set below may carry these markers; never the browser.
		unset( $request['repository_check_skipped'], $request['repository_check_rate_limit'], $request['connect_verified'], $request['connect_existing'], $request['selected_commit'] );
		$reinstall = in_array( $action, array( 'edit-plugin', 'edit-theme' ), true )
			&& $this->enabled( $request, 'reinstall_after_save' );
		if ( $reinstall ) {
			$reinstall_action = self::package_nonce_action( str_replace( 'edit-', 'update-', $action ), $target_identifier );
			$this->assert_htmx_nonce( $reinstall_action, '_ran_booster_reinstall_nonce' );
			check_admin_referer( $reinstall_action, '_ran_booster_reinstall_nonce' );
		}
		try {
			PackageMutationGuard::assert_admin_action_allowed( $action, $request );
		} catch ( RuntimeException $failure ) {
			status_header( 403 );
			$dashboard->add_failure_message(
				new WP_Error( 'ran_booster_unsupported_package_operation', $failure->getMessage(), self::failure_feedback( $action ) ),
				$failure,
				array(
					'operation' => $action,
					'step'      => 'package_mutation_guard',
				)
			);
			return $this->fail_scoped_edit_htmx( $dashboard, $action, 403, fallback_message: $failure->getMessage() );
		}
		$stored_package = null;
		if ( in_array( $action, array( 'edit-plugin', 'edit-theme' ), true ) ) {
			$stored_package = $this->stored_package_with_available_provider( $dashboard, $action, $request, $target_identifier );
			if ( ! $stored_package instanceof Package ) {
				return self::is_branch_switch_dialog_submit()
					? $this->fail_scoped_edit_htmx( $dashboard, $action, 409 )
					: false;
			}
		}
		if ( $is_connect && AdminHttpTransport::is_htmx_request() && $this->enabled( $request, 'connect_consent_dialog' ) ) {
			$response = $this->build_connect_branch_dialog_htmx_response( $action, $request );
			AdminHttpTransport::send_htmx_fragment( $response['status'], $response['html'], $response['headers'] );
		}
		$connect = null;
		if ( $is_connect ) {
			$connect = $this->admit_connect( $dashboard, $action, $request );
			if ( null === $connect ) {
				return false;
			}
			$request = $connect['request'];
		}
		$submitted_policy = is_string( $request['deployment_policy'] ?? null )
			? sanitize_key( wp_unslash( $request['deployment_policy'] ) )
			: ( $stored_package instanceof Package ? $stored_package->get_deployment_policy()->value : '' );
		if ( in_array( $action, array( 'install-plugin', 'install-theme', 'edit-plugin', 'edit-theme' ), true ) ) {
			// Choosing a saved credential needs secret authority; a package keeps its own under its capabilities (#1318).
			if ( PackageRepositoryRequestResolver::chooses_credential( $request, $stored_package )
				&& ! CredentialAuthority::held() ) {
				status_header( 403 );
				$credential_error = __( 'You do not have permission to choose a repository credential. Nothing was saved.', 'ran-booster' );
				$dashboard->add_message( new WP_Error( 'ran_booster_credential_authority_missing', $credential_error, self::failure_feedback( $action ) ) );
				return $this->fail_scoped_edit_htmx( $dashboard, $action, 403, fallback_message: $credential_error );
			}
			$request = $this->resolve( $dashboard, $action, $request, $stored_package );
			if ( null === $request ) {
				return isset( self::$form_field_errors[ 'edit:' . ( 'edit-plugin' === $action ? 'plugin' : 'theme' ) ] ) && ! self::is_branch_switch_dialog_submit()
					? false
					: $this->fail_scoped_edit_htmx( $dashboard, $action, 400 );
			}
		}
		if ( in_array( $action, array( 'edit-plugin', 'edit-theme' ), true )
			&& $stored_package instanceof Package
			&& PackageSource::BRANCH === $stored_package->get_source()
			&& is_string( $request['branch'] ?? null )
			&& trim( $request['branch'] ) !== trim( (string) $stored_package->get_branch() ) ) {
			$confirmed_commit = $this->verify_branch_switch_confirmation(
				$dashboard,
				$action,
				'edit-plugin' === $action ? 'plugin' : 'theme',
				$stored_package,
				$request,
				$submitted_policy
			);
			if ( null === $confirmed_commit ) {
				return false;
			}
			$request['selected_commit'] = $confirmed_commit;
		}
		if ( null !== $connect ) {
			// A confirmed older build must match the exact blocked commit and the current branch head; if the branch moved, fail closed so the downgrade check runs again.
			$resolved_ref = is_string( $request['resolved_ref'] ?? null ) ? $request['resolved_ref'] : '';
			if ( '' !== $connect['older_commit']
				&& self::is_commit_sha( $resolved_ref )
				&& hash_equals( $connect['older_commit'], $resolved_ref ) ) {
				$request['selected_commit'] = $connect['older_commit'];
			}
			$request['connect_verified'] = $connect['identifier'];
			if ( $connect['working_copy'] ) {
				$request['connect_existing'] = true;
			}
		}
		foreach ( self::EXPECTED_PACKAGE_FIELDS as $field ) {
			if ( is_string( $request[ $field ] ?? null ) ) {
				$request[ $field ] = wp_unslash( $request[ $field ] );
			}
		}
		if ( $is_target_action ) {
			if ( '' !== $target_identifier ) {
				$request[ $identifier_field ] = $target_identifier;
			} else {
				unset( $request[ $identifier_field ] );
			}
		}

		$result = $dashboard->post_package_operation( $action, $request );
		if ( is_string( $result )
			&& null !== $connect
			&& AdminHttpTransport::is_htmx_request()
			&& 'ran-booster-connect-branch-form' === ( $_SERVER['HTTP_HX_TRIGGER'] ?? null ) ) {
			\RAN\Activity\ActivityStore::announce_held();
			AdminHttpTransport::redirect( $result, null, htmx_full_redirect: true );
		}

		return $result;
	}

	/** @param array<string, mixed> $request */
	private function recover( Dashboard $dashboard, string $action, array $request ): bool|string {
		$type = 'recover-plugin' === $action ? 'plugin' : 'theme';
		if ( ! current_user_can( 'manage_options' ) || ! current_user_can( 'update_' . $type . 's' ) ) {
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
			$recovery_nonce_action = $unregistered
				? self::unregistered_recovery_action( $type, $fields['identifier'], $fields['adoption_token'], $fields['digest'] )
				: self::recovery_action( $type, $fields['identifier'], $fields['adoption_token'], $fields['digest'], $installed_digest );
		} catch ( Throwable $failure ) {
			status_header( 400 );
			$dashboard->add_failure_message( new WP_Error( 'ran_booster_recovery_failed', __( 'Booster could not confirm safe management removal. Refresh this page and review the current management and operation state before trying again.', 'ran-booster' ), self::failure_feedback( $action ) ), $failure, array( 'step' => 'package_recovery' ) );
			return false;
		}
		$this->assert_htmx_nonce( $recovery_nonce_action );
		try {
			check_admin_referer( $recovery_nonce_action );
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
			status_header( 400 );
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
		if ( ! current_user_can( 'manage_options' ) || ! current_user_can( $capability ) ) {
			wp_die( esc_html__( 'You do not have sufficient permissions to manage these packages.', 'ran-booster' ) );
		}
		$this->assert_htmx_nonce( $action );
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
		$operation        = null;
		$scoped_edit_htmx = self::is_scoped_edit_htmx_request( $action );
		$captured_lock    = null;
		try {
			if ( null === $this->operations ) {
				throw new LogicException( 'Package operations are not configured.' );
			}
			// Only manage() sets these after admit_connect(), after dropping any browser-supplied copy.
			$connect          = in_array( $action, array( 'install-plugin', 'install-theme' ), true ) && is_string( $request['connect_verified'] ?? null )
				? $request['connect_verified']
				: null;
			$connect_existing = null !== $connect && true === ( $request['connect_existing'] ?? null );
			$operation        = PackageOperation::from_input( $action, $request, $connect_existing, $connect_existing ? $connect : null );
			$readopt          = 'unlink' === $operation->operation
				&& $this->enabled( $request, 'readopt' )
				&& PackageStatusProjection::can_readopt( $operation->package_type )
				? $this->capture_readopt_target( $operation )
				: null;
			$reinstall        = 'edit' === $operation->operation
				&& $this->enabled( $request, 'reinstall_after_save' );
			try {
				$result = null === $connect
					? $this->operations->execute( $operation )
					: $this->operations->connect( $operation, $connect, $this->connect_ready( $operation, $connect ) );
			} finally {
				$captured_lock = $scoped_edit_htmx ? WordPressUpdaterLock::take_refusal() : null;
			}
			if ( $reinstall && 'edited' === ( $result['status'] ?? null ) && ( $result['package'] ?? null ) instanceof Package ) {
				$dashboard->mark_package_edit_saved();
				$dashboard->add_message(
					array(
						'type'     => 'info',
						'feedback' => 'package_saved_before_reinstall',
						'message'  => __( 'Package settings were saved before the reinstall.', 'ran-booster' ),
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
			return $this->fail_scoped_edit_htmx( $dashboard, $action, 400, $captured_lock );
		} catch ( DeploymentStorageFailure $failure ) {
			if ( null !== $failure->get_active_correlation_id() ) {
				$this->active_deployment( $dashboard, $failure, $action );
				return self::is_branch_switch_dialog_submit()
					? $this->fail_scoped_edit_htmx( $dashboard, $action, 409, $captured_lock )
					: false;
			}
			$this->manual_failure( $dashboard, $add_context_message, $failure, $action );
			return $this->fail_scoped_edit_htmx( $dashboard, $action, 400, $captured_lock );
		} catch ( PackageRepositoryChangeRejected ) {
			status_header( 409 );
			$add_context_message(
				new WP_Error( 'ran_booster_package_repository_change_rejected', __( 'To use a different Git provider or repository, stop managing this package and connect it again.', 'ran-booster' ), self::failure_feedback( $action ) ),
				array(
					'operation' => $action,
					'step'      => 'package_repository_change',
				)
			);
			return self::is_branch_switch_dialog_submit()
				? $this->fail_scoped_edit_htmx( $dashboard, $action, 409, $captured_lock )
				: false;
		} catch ( PackageFolderMismatch $failure ) {
			$this->folder_mismatch( $action, $failure, $add_context_message );
			return $this->fail_scoped_edit_htmx( $dashboard, $action, 400, $captured_lock );
		} catch ( UnsupportedRuntimeException ) {
			$this->coded_refusal( $action, DeploymentOutcome::CODE_DEPLOYMENT_MULTISITE_UNSUPPORTED, $add_context_message );
			return $this->fail_scoped_edit_htmx( $dashboard, $action, 400, $captured_lock );
		} catch ( DeploymentCheckFailure $failure ) {
			// Refused before admission with a closed code whose copy exists; nothing was recorded.
			$this->coded_refusal( $action, $failure->outcome_code, $add_context_message, $operation );
			return $this->fail_scoped_edit_htmx( $dashboard, $action, 400, $captured_lock );
		} catch ( Throwable $failure ) {
			$this->manual_failure( $dashboard, $add_context_message, $failure, $action );
			return $this->fail_scoped_edit_htmx( $dashboard, $action, 400, $captured_lock );
		}

		$install_another  = 'install' === $operation->operation && $this->enabled( $request, 'install_another' );
		$status           = $result['status'] ?? null;
		$branch_installed = 'edit' === $operation->operation && 'succeeded' === $status;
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
					'outcome_code' => 'linked' === $status ? 'connected_existing' : 'connected_replaced',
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

			return $this->success_redirect( $operation, $result['package'], $list_arguments, $install_another, $reinstall || 'edited' === $status, $result_operation, $check_branch, $rate_limit, $check_release );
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
			return self::is_branch_switch_dialog_submit()
				? $this->fail_scoped_edit_htmx( $dashboard, $action, 409, $captured_lock )
				: false;
		}
		if ( 'failed' === $status && array_key_exists( 'correlation_id', $result ) ) {
			$deployment_action = 'edit' === $operation->operation ? 'update-' . $operation->package_type : $action;

			$this->terminal_deployment_failure( $dashboard, $add_context_message, $result, $deployment_action, $operation );
			return $this->fail_scoped_edit_htmx( $dashboard, $action, 400, $captured_lock );
		}
		if ( 'failed' === $status && is_string( $result['outcome_code'] ?? null ) ) {
			if ( 'install' === $operation->operation ) {
				return $this->coded_refusal( $action, $result['outcome_code'], $add_context_message, $operation );
			}

			$this->removal_failure( $operation, $result['outcome_code'], $add_context_message );
			return $this->fail_scoped_edit_htmx( $dashboard, $action, 400, $captured_lock );
		}

		$this->manual_failure( $dashboard, $add_context_message, null, $action );
		return $this->fail_scoped_edit_htmx( $dashboard, $action, 400, $captured_lock );
	}

	/** @return array{operation: string, identifier: string}|null */
	public function add_success_notice( Dashboard $dashboard, string $type ): ?array {
		foreach ( array( 'ran_booster_result', 'ran_booster_package', '_ran_booster_notice_nonce' ) as $key ) {
			if ( ! isset( $_GET[ $key ] ) || ! is_scalar( $_GET[ $key ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The complete marker is verified below.
				return null;
			}
		}
		$operation  = sanitize_key( wp_unslash( (string) $_GET['ran_booster_result'] ) );
		$identifier = wp_unslash( (string) $_GET['ran_booster_package'] );
		$nonce      = wp_unslash( (string) $_GET['_ran_booster_notice_nonce'] );
		// Keep literal %XX sequences intact for nonce matching while rejecting invalid UTF-8 and ASCII control characters.
		if ( '' === $identifier
			|| trim( $identifier ) !== $identifier
			|| strlen( $identifier ) > 255
			|| 1 !== preg_match( '//u', $identifier )
			|| 1 === preg_match( '/[\x00-\x1F\x7F]/', $identifier ) ) {
			return null;
		}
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
					'type'         => 'warning',
					'feedback'     => 'package_edit_unverified',
					'summary_only' => true,
					'message'      => $rate_limited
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
			default => null,
		};
		$is_plugin = 'plugin' === $type;
		$message   = array(
			'type'    => 'success',
			'message' => match ( true ) {
				/* translators: 1: package type, 2: completed operation. */
				null !== $completed => sprintf( __( '%1$s was successfully %2$s.', 'ran-booster' ), ( $is_plugin ? __( 'Plugin', 'ran-booster' ) : __( 'Theme', 'ran-booster' ) ), $completed ),
				'unlink' === $operation => ( $is_plugin ? __( 'Plugin is no longer managed by Booster.', 'ran-booster' ) : __( 'Theme is no longer managed by Booster.', 'ran-booster' ) ),
				default => ( $is_plugin ? __( 'Plugin was deleted and is no longer managed by Booster.', 'ran-booster' ) : __( 'Theme was deleted and is no longer managed by Booster.', 'ran-booster' ) ),
			},
		);
		$message['feedback'] = 'package_' . str_replace( '-', '_', $operation );
		if ( in_array( $operation, array( 'edit', 'edit-installed' ), true ) ) {
			$message['saved_package'] = $identifier;
			$message['saved_type']    = $type;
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
					'working_copy'           => __( 'version-controlled working copy', 'ran-booster' ),
				)
			);
			if ( 'unavailable' === $result->runner_status && $result->queued > 0 ) {
				$message .= ' ' . __( 'The updates remain queued, but WordPress could not schedule the deployment runner; request it in Activity.', 'ran-booster' );
			}

			$skipped_count = $result->skipped();
			$bulk_notice   = array(
				'type'            => $skipped_count > 0 || 'unavailable' === $result->runner_status ? 'warning' : 'success',
				'message'         => $message,
				'code'            => 'bulk_update_queue',
				'queued_updates'  => $result->queued,
				'skipped_updates' => $skipped_count,
			);
			if ( $skipped_count > 0 ) {
				$skip_title_template = 'plugin' === $type
					/* translators: %d: number of skipped plugins. */
					? _n( '%d plugin skipped.', '%d plugins skipped.', $skipped_count, 'ran-booster' )
					/* translators: %d: number of skipped themes. */
					: _n( '%d theme skipped.', '%d themes skipped.', $skipped_count, 'ran-booster' );
				$bulk_notice['title'] = sprintf( $skip_title_template, $skipped_count );
			}

			$add_context_message(
				$bulk_notice,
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
			BulkPackageAction::POLICY_DISABLED => _x( 'Disabled', 'updates policy', 'ran-booster' ),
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

	/**
	 * Decode and normalize an existing-package target identifier once at the HTTP controller boundary.
	 *
	 * Keeps target-bound nonce verification, stored-package lookup, and PackageOperation parsing
	 * bound to the exact same canonical identifier under WordPress magic quotes.
	 */
	private static function canonical_target_identifier( mixed $raw_identifier ): string {
		return is_string( $raw_identifier ) ? trim( wp_unslash( $raw_identifier ) ) : '';
	}

	/** @param array<string, mixed> $request */
	private function stored_package_with_available_provider( Dashboard $dashboard, string $action, array $request, string $identifier ): ?Package {
		try {
			if ( '' === $identifier ) {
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
		status_header( 409 );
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
		$field_context = ( in_array( $action, array( 'install-plugin', 'install-theme' ), true ) ? 'create:' : 'edit:' )
			. ( str_ends_with( $action, '-theme' ) ? 'theme' : 'plugin' );
		$field_errors  = $this->validate_package_field_formats( $action, $request, $stored_package );
		if ( array() !== $field_errors ) {
			status_header( 400 );
			self::record_form_field_errors( $field_context, $field_errors );
			\RAN\Logging\BoosterLogger::log(
				'package form validation failed',
				array(
					'operation' => $action,
					'reason'    => 'invalid_field_format',
					'step'      => 'package_form_validation',
				)
			);
			return null;
		}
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
			// Switching a Branch-managed package to another branch resets Automatic to Manual so the operator opts back in intentionally (#1505).
			if ( $stored_package instanceof Package
				&& PackageSource::BRANCH === $stored_package->get_source()
				&& is_string( $resolved['branch'] ?? null )
				&& $resolved['branch'] !== (string) $stored_package->get_branch()
				&& DeploymentPolicy::AUTOMATIC->value === ( $resolved['deployment_policy'] ?? null ) ) {
				$resolved['deployment_policy'] = DeploymentPolicy::MANUAL->value;
			}
			return $resolved;
		} catch ( InvalidProviderCode | UnknownProvider $failure ) {
			$message = __( 'The selected Git provider is not available.', 'ran-booster' );
		} catch ( UnsupportedProviderCapability $failure ) {
			$message = __( 'The selected Git provider does not yet support this package operation.', 'ran-booster' );
		} catch ( InvalidPackageSubdirectory $failure ) {
			status_header( 400 );
			self::record_form_field_errors(
				$field_context,
				array(
					'subdirectory' => __( 'Enter a repository-relative subdirectory. Do not use a leading slash, empty path segments, or current-directory and parent-directory segments.', 'ran-booster' ),
				)
			);
			return null;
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
		status_header( 400 );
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
	 * Admit a Connect request from the install form: verify the package is still installed, connectable,
	 * and matches the requested repository, enforcing Disabled updates for working copies or explicit replacement consent.
	 *
	 * @param array<string, mixed> $request
	 * @return array{request: array<string, mixed>, identifier: string, older_commit: string, working_copy: bool}|null
	 */
	private function admit_connect( Dashboard $dashboard, string $action, array $request ): ?array {
		$type         = 'install-plugin' === $action ? 'plugin' : 'theme';
		$identifier   = wp_unslash( (string) $request['connect'] );
		$older_commit = '1' === ( $request['confirm_older'] ?? null ) && is_string( $request['connect_older_commit'] ?? null )
			? trim( wp_unslash( $request['connect_older_commit'] ) )
			: '';
		if ( ! self::is_commit_sha( $older_commit ) ) {
			$older_commit = '';
		}
		unset( $request['connect'], $request['connect_older_commit'], $request['expected_identifier'], $request['selected_commit'], $request['install_another'], $request['file'], $request['stylesheet'] );
		$facts   = PackageConnectionEligibility::connect_facts( $type, $identifier );
		$named   = null !== $facts ? $this->connection( $type, $identifier, $facts, true ) : null;
		$refusal = null;
		if ( null === $facts || null === $named ) {
			$refusal = 'plugin' === $type
				? __( 'This plugin can\'t be connected. Choose another plugin, or refresh the page.', 'ran-booster' )
				: __( 'This theme can\'t be connected. Choose another theme, or refresh the page.', 'ran-booster' );
		} elseif ( ! $this->names_requested_repository( $named, $request ) ) {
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
		return array(
			'request'      => $request,
			'identifier'   => $identifier,
			'older_commit' => $facts['working_copy'] ? '' : $older_commit,
			'working_copy' => $facts['working_copy'],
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
			$facts = PackageConnectionEligibility::connect_facts( $type, $identifier, true );
			$named = null !== $facts ? $this->connection( $type, $identifier, $facts, true ) : null;

			return null !== $named
				&& $this->names_requested_repository(
					$named,
					array(
						'provider'   => (string) $operation->provider_code,
						'repository' => (string) $operation->repository,
					)
				);
		};
	}

	/**
	 * @param array{update_uri: string, version: ?string, working_copy: bool} $facts
	 * @return array{provider: string, repository: string, wordpress_org: bool}|null
	 */
	private function connection( string $type, string $identifier, array $facts, bool $fresh = false ): ?array {
		$providers = null === $this->providers ? array() : array_values( $this->providers->metadata() );
		$transient = 'plugin' === $type ? 'update_plugins' : 'update_themes';
		$ext_cache = $fresh && function_exists( 'wp_using_ext_object_cache' ) && wp_using_ext_object_cache();
		if ( $ext_cache && function_exists( 'wp_cache_get' ) ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Honor WordPress Core's pre-transient filter during a forced persistent external-cache read.
			$record = function_exists( 'apply_filters' ) ? apply_filters( "pre_site_transient_{$transient}", false, $transient ) : false;
			if ( false === $record ) {
				$record = wp_cache_get( $transient, 'site-transient', true );
				// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Honor WordPress Core's site-transient filter after a forced persistent external-cache read.
				$record = function_exists( 'apply_filters' ) ? apply_filters( "site_transient_{$transient}", $record, $transient ) : $record;
			}
		} else {
			if ( $fresh && ! $ext_cache && function_exists( 'wp_cache_delete' ) ) {
				$multisite = function_exists( 'is_multisite' ) && is_multisite();
				$prefix    = $multisite ? ( function_exists( 'get_current_network_id' ) ? get_current_network_id() : 1 ) . ':' : '';
				$group     = $multisite ? 'site-options' : 'options';
				foreach ( $multisite ? array( '_site_transient_' . $transient, 'notoptions' ) : array( '_site_transient_' . $transient, 'alloptions', 'notoptions' ) as $key ) {
					wp_cache_delete( $prefix . $key, $group );
				}
			}
			$record = get_site_transient( $transient );
		}

		return ( new PackageConnectionEligibility( $providers, $record ) )
			->branch_connection( $identifier, $facts['update_uri'], $facts['version'], ! PackageSourceGate::pauses( PackageSource::BRANCH, fresh: $fresh ) );
	}

	/**
	 * An `Update URI` that names a repository must name the requested one; an empty URI names none.
	 *
	 * @param array{provider: string, repository: string, wordpress_org?: bool} $named
	 * @param array<string, mixed>                                              $request
	 */
	private function names_requested_repository( array $named, array $request ): bool {
		if ( '' === $named['repository'] ) {
			return true;
		}
		$provider   = is_string( $request['provider'] ?? null ) ? sanitize_key( wp_unslash( $request['provider'] ) ) : '';
		$repository = is_string( $request['repository'] ?? null ) ? trim( wp_unslash( $request['repository'] ) ) : '';

		return $provider === $named['provider'] && 0 === strcasecmp( $repository, $named['repository'] );
	}

	/**
	 * Handle a no-JS Look up submission on the install form using the shared repository picker controller.
	 *
	 * @param array<string, mixed> $request
	 */
	private function handle_no_js_lookup( string $package_type, array $request ): void {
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
			$mode   = 'lookup';
			$result = $this->repository_picker->dispatch( $provider, 'lookup', '', $repository, $credential_id );
		} elseif ( '' !== $repository ) {
			$mode   = '' !== $credential_id ? 'accessible' : 'public';
			$result = $this->repository_picker->dispatch( $provider, $mode, $repository, '', $credential_id );
		} elseif ( '' !== $credential_id ) {
			$mode   = 'accessible';
			$result = $this->repository_picker->dispatch( $provider, 'accessible', '', '', $credential_id );
		} else {
			$mode   = 'lookup';
			$result = array(
				'success' => false,
				'status'  => 400,
				'data'    => array(
					'reason'  => 'invalid_repository_format',
					'field'   => 'repository',
					'message' => __( 'Enter a repository in owner/repo format.', 'ran-booster' ),
				),
			);
		}

		PackagePagePresenter::record_install_lookup_result(
			$package_type,
			array(
				'mode'    => $mode,
				'success' => $result['success'],
				'status'  => $result['status'],
				'data'    => $result['data'],
			)
		);
	}

	/**
	 * Store or clear request-scoped no-JS branch lookup/list/switch feedback for a branch field.
	 *
	 * @internal
	 * @param array<string, mixed>|null $result
	 */
	public static function record_branch_field_result( string $context, ?array $result ): void {
		if ( null === $result ) {
			unset( self::$branch_field_results[ $context ] );
			return;
		}
		self::$branch_field_results[ $context ] = $result;
	}

	/** @internal */
	public static function has_branch_field_result( string $context ): bool {
		return isset( self::$branch_field_results[ $context ] );
	}

	/**
	 * Consume request-scoped no-JS branch lookup/list/switch feedback for a branch field.
	 *
	 * @internal
	 * @return array<string, mixed>|null
	 */
	public static function take_branch_field_result( string $context ): ?array {
		$result = self::$branch_field_results[ $context ] ?? null;
		unset( self::$branch_field_results[ $context ] );

		return is_array( $result ) ? $result : null;
	}

	/**
	 * Store or clear request-scoped package form field validation errors for a context (#1445).
	 *
	 * @internal
	 * @param array<string, string> $errors
	 */
	public static function record_form_field_errors( string $context, array $errors ): void {
		$filtered = array();
		foreach ( $errors as $field => $message ) {
			$trimmed = trim( $message );
			if ( '' !== $trimmed ) {
				$filtered[ $field ] = $trimmed;
			}
		}
		if ( array() === $filtered ) {
			unset( self::$form_field_errors[ $context ] );
			return;
		}

		self::$form_field_errors[ $context ] = $filtered;
	}

	/**
	 * Consume all request-scoped package form field validation errors for a context (#1445).
	 *
	 * @internal
	 * @return array<string, string>
	 */
	public static function take_form_field_errors( string $context ): array {
		$errors = self::$form_field_errors[ $context ] ?? array();
		unset( self::$form_field_errors[ $context ] );

		return $errors;
	}

	/**
	 * Consume one request-scoped package form field validation error when rendering a field template standalone (#1445).
	 *
	 * @internal
	 */
	public static function take_form_field_error( string $context, string $field ): ?string {
		$message = self::$form_field_errors[ $context ][ $field ] ?? null;
		unset( self::$form_field_errors[ $context ][ $field ] );
		if ( isset( self::$form_field_errors[ $context ] ) && array() === self::$form_field_errors[ $context ] ) {
			unset( self::$form_field_errors[ $context ] );
		}

		return is_string( $message ) && '' !== $message ? $message : null;
	}

	/**
	 * Validate Install/Connect and Branch-managed Edit form field formats before provider resolution (#1445).
	 *
	 * @param array<string, mixed> $request
	 * @return array<string, string>
	 */
	private function validate_package_field_formats( string $action, array $request, ?Package $stored_package ): array {
		$is_install = in_array( $action, array( 'install-plugin', 'install-theme' ), true );
		$errors     = array();

		if ( $is_install ) {
			$repository_input = $request['repository'] ?? null;
			$raw_repository   = is_string( $repository_input ) ? wp_unslash( $repository_input ) : '';
			if ( ! self::is_valid_repository_submit_format( $raw_repository ) ) {
				$errors['repository'] = __( 'Enter a repository in owner/repo format.', 'ran-booster' );
			}
			$requested_source = is_string( $request['source'] ?? null )
				? sanitize_key( wp_unslash( $request['source'] ) )
				: '';
			if ( PackageSource::RELEASE_ASSET->value === $requested_source ) {
				return $errors;
			}
		}

		if ( ! $is_install && ( ! $stored_package instanceof Package || PackageSource::BRANCH !== $stored_package->get_source() ) ) {
			return $errors;
		}

		$branch_input  = $request['branch'] ?? '';
		$raw_branch    = is_string( $branch_input ) ? trim( wp_unslash( $branch_input ) ) : '';
		$stored_branch = $stored_package instanceof Package ? trim( (string) $stored_package->get_branch() ) : '';
		if ( '' !== $raw_branch && ( $is_install || $raw_branch !== $stored_branch ) ) {
			if ( ! GitReferenceSyntax::is_valid_named_reference( $raw_branch ) ) {
				$errors['branch'] = __( 'Enter a valid branch name.', 'ran-booster' );
			} else {
				try {
					CredentialShapedRef::assert_safe( $raw_branch );
				} catch ( CredentialShapedRef ) {
					$errors['branch'] = __( 'This branch name resembles a credential and cannot be used. Rename the branch in the repository.', 'ran-booster' );
				}
			}
		}

		$subdirectory_input = $request['subdirectory'] ?? null;
		if ( null !== $subdirectory_input ) {
			try {
				PackageDirectory::normalize( is_string( $subdirectory_input ) ? wp_unslash( $subdirectory_input ) : $subdirectory_input );
			} catch ( InvalidArgumentException ) {
				$errors['subdirectory'] = __( 'Enter a repository-relative subdirectory. Do not use a leading slash, empty path segments, or current-directory and parent-directory segments.', 'ran-booster' );
			}
		}

		return $errors;
	}

	private static function is_valid_repository_submit_format( string $repository ): bool {
		try {
			RepositoryLocator::require_valid( $repository );
		} catch ( InvalidArgumentException ) {
			return false;
		}

		return true;
	}

	public function handle_list_branches(): void {
		$this->handle_branch_ajax( 'list' );
	}

	public function handle_lookup_branch(): void {
		$this->handle_branch_ajax( 'lookup' );
	}

	/**
	 * Print escaped `ran_booster[...]` hidden inputs, double-encoding entity-sensitive opaque values.
	 *
	 * @param array<string, string> $fields
	 * @param list<string>          $double_encoded
	 */
	private static function render_hidden_inputs( array $fields, array $double_encoded = array() ): void {
		foreach ( $fields as $name => $value ) {
			$escaped = in_array( $name, $double_encoded, true )
				? htmlspecialchars( $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', true )
				: esc_attr( $value );
			echo '<input type="hidden" name="ran_booster[' . esc_attr( $name ) . ']" value="' . $escaped . '">' . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Values escaped via htmlspecialchars() or esc_attr() above.
		}
	}

	/**
	 * Build safe error HTML for a Direct Branch Switch failure or rate-limit payload.
	 *
	 * @param array<string, mixed> $data
	 */
	private static function resolve_branch_switch_error_html( array $data ): string {
		$rate_limit = is_array( $data['rate_limit'] ?? null ) ? $data['rate_limit'] : null;
		if ( null !== $rate_limit ) {
			$error_html = ProviderFailure::rate_limit_html( $rate_limit );
			$suffix     = is_string( $data['message_suffix'] ?? null ) ? trim( $data['message_suffix'] ) : '';
			return '' !== $suffix ? $error_html . ' ' . esc_html( $suffix ) : $error_html;
		}
		if ( ! is_string( $data['message'] ?? null ) || '' === trim( $data['message'] ) ) {
			$data['message'] = __( 'The target branch could not be checked. No package was installed and no package settings were changed.', 'ran-booster' );
		}

		return self::branch_switch_error_html( $data );
	}

	/**
	 * Build the server-rendered HTMX Branch Connect consent dialog fragment (or retargeted refusal notice).
	 *
	 * @internal
	 * @param array<string, mixed> $request
	 * @return array{status:int,headers:array<string,string>,html:string}
	 */
	public function build_connect_branch_dialog_htmx_response( string $action, array $request ): array {
		$type       = 'install-plugin' === $action ? 'plugin' : 'theme';
		$is_theme   = 'theme' === $type;
		$identifier = is_string( $request['connect'] ?? null ) ? wp_unslash( $request['connect'] ) : '';
		$facts      = '' !== $identifier ? PackageConnectionEligibility::connect_facts( $type, $identifier, true ) : null;
		$named      = null !== $facts ? $this->connection( $type, $identifier, $facts, true ) : null;
		$refusal    = null;
		if ( null === $facts || null === $named ) {
			$refusal = $is_theme
				? __( 'This theme can\'t be connected. Choose another theme, or refresh the page.', 'ran-booster' )
				: __( 'This plugin can\'t be connected. Choose another plugin, or refresh the page.', 'ran-booster' );
		} elseif ( ! $this->names_requested_repository( $named, $request ) ) {
			$refusal = __( 'Its Update URI names a different repository. Choose that repository to connect it.', 'ran-booster' );
		}
		if ( null !== $refusal ) {
			$notice = Component\AdminNotice::markup(
				'error',
				'<p data-ran-booster-ui-notice-primary>' . esc_html( $refusal ) . '</p>',
				array(
					'id'         => 'ran-booster-package-mutation-error',
					'global'     => true,
					'attributes' => array(
						'data-ran-booster-admin-mutation-error' => true,
						'role'     => 'alert',
						'tabindex' => '-1',
					),
				)
			);
			return array(
				'status'  => 400,
				'headers' => array(
					'HX-Retarget' => '#ran-booster-package-mutation-error',
					'HX-Reswap'   => 'outerHTML',
					'HX-Reselect' => '#ran-booster-package-mutation-error',
				),
				'html'    => $notice,
			);
		}

		$working_copy = $facts['working_copy'];
		$name         = $this->installed_display_name( $type, $identifier );
		$marker       = $working_copy ? $this->working_copy_marker( $type, $identifier ) : '';
		$provider     = is_string( $request['provider'] ?? null ) ? sanitize_key( wp_unslash( $request['provider'] ) ) : '';
		$provider_lbl = '' !== $provider && isset( $this->providers?->metadata()[ $provider ] )
			? $this->providers->metadata()[ $provider ]->label
			: __( 'the Git provider', 'ran-booster' );
		$branch       = is_string( $request['branch'] ?? null ) ? trim( wp_unslash( $request['branch'] ) ) : '';
		$repository   = is_string( $request['repository'] ?? null ) ? trim( wp_unslash( $request['repository'] ) ) : '';
		$cred_id      = is_string( $request['credential_id'] ?? null ) ? sanitize_text_field( wp_unslash( $request['credential_id'] ) ) : '';
		$repo_id      = is_string( $request['provider_repository_id'] ?? null )
			? (string) preg_replace( '/[\x00-\x1F\x7F]/u', '', wp_unslash( $request['provider_repository_id'] ) )
			: '';
		$id_source    = is_string( $request['provider_repository_identity_source'] ?? null )
			? sanitize_key( wp_unslash( $request['provider_repository_identity_source'] ) )
			: 'manual';
		$subdir       = is_string( $request['subdirectory'] ?? null ) ? trim( wp_unslash( $request['subdirectory'] ) ) : '';
		$policy       = $working_copy
			? DeploymentPolicy::DISABLED->value
			: ( is_string( $request['deployment_policy'] ?? null ) ? sanitize_key( wp_unslash( $request['deployment_policy'] ) ) : DeploymentPolicy::MANUAL->value );
		$admin_url    = is_multisite() ? network_admin_url( 'admin.php' ) : admin_url( 'admin.php' );
		$action_url   = add_query_arg(
			array(
				'page'    => 'ran-booster-' . $type . 's-create',
				'connect' => rawurlencode( $identifier ),
			),
			$admin_url
		);
		$dialog_tone  = $working_copy ? 'sage' : 'mist';
		$target_title = '' !== $branch
			/* translators: %s: repository branch name. */
			? sprintf( __( 'Branch %s', 'ran-booster' ), $branch )
			: __( 'Default branch', 'ran-booster' );
		$title = $working_copy
			/* translators: %s: plugin or theme name. */
			? sprintf( __( 'Connect %s without changing files?', 'ran-booster' ), $name )
			: ( $is_theme ? __( 'Connect installed theme', 'ran-booster' ) : __( 'Connect installed plugin', 'ran-booster' ) );
		/* translators: %s: plugin or theme name. */
		$description  = $working_copy ? '' : sprintf( __( 'Replace the files of %s?', 'ran-booster' ), $name );
		$branch_label = '' !== $branch
			/* translators: %s: repository branch name. */
			? sprintf( __( 'branch %s', 'ran-booster' ), $branch )
			: __( 'default branch', 'ran-booster' );
		$summary = $working_copy
			? sprintf(
				/* translators: 1: plugin or theme, 2: version-control folder such as .git. */
				__( 'This %1$s is a working copy (%2$s). Booster will connect it without changing its files, with Updates set to Disabled.', 'ran-booster' ),
				$is_theme ? __( 'theme', 'ran-booster' ) : __( 'plugin', 'ran-booster' ),
				$marker
			)
			: ( $is_theme
				? sprintf(
					/* translators: 1: Git provider label, 2: branch label (e.g. "branch main" or "default branch"). */
					__( 'When connecting an already installed theme, Booster downloads and replaces its files from %1$s (%2$s). Any file changes you have made locally will be lost.', 'ran-booster' ),
					$provider_lbl,
					$branch_label
				)
				: sprintf(
					/* translators: 1: Git provider label, 2: branch label (e.g. "branch main" or "default branch"). */
					__( 'When connecting an already installed plugin, Booster downloads and replaces its files from %1$s (%2$s). Any file changes you have made locally will be lost.', 'ran-booster' ),
					$provider_lbl,
					$branch_label
				)
			);
		$confirm_label = $working_copy
			? ( $is_theme ? __( 'Connect theme', 'ran-booster' ) : __( 'Connect plugin', 'ran-booster' ) )
			: __( 'Replace files and connect', 'ran-booster' );
		$primary_class = Component\ButtonClasses::primary();
		$outline_class = Component\ButtonClasses::for( 'neutral', 'outline' );

		ob_start();
		?>
		<div
			data-ran-booster-connect-branch-dialog-fragment
			data-ran-booster-dialog-title="<?php echo esc_attr( $title ); ?>"
			<?php if ( '' !== $description ) { ?>
				data-ran-booster-dialog-description="<?php echo esc_attr( $description ); ?>"
			<?php } ?>
			data-ran-booster-dialog-tone="<?php echo esc_attr( $dialog_tone ); ?>"
			data-ran-booster-dialog-class="ran-booster-connect-branch-confirmation-dialog"
		>
			<div class="ran-booster-switch-confirmation ran-booster-connect-release-dialog" data-ran-booster-dialog-body>
				<form
					id="ran-booster-connect-branch-form"
					method="post"
					action="<?php echo esc_url( $action_url ); ?>"
					hx-post="<?php echo esc_url( wp_make_link_relative( $action_url ) ); ?>"
					hx-target="#wpbody-content"
					hx-select="#wpbody-content"
					hx-swap="outerHTML show:none"
					hx-sync="this:drop"
					data-ran-booster-enhanced-mutation
					data-ran-booster-error-target="#ran-booster-package-mutation-error"
					data-ran-booster-suppresses-leave-guard
					data-ran-booster-connect-branch-form
				>
					<?php
					Component\NonceField::print( $action );
					self::render_hidden_inputs(
						array(
							'action'                 => $action,
							'connect'                => $identifier,
							'provider'               => $provider,
							'repository'             => $repository,
							'credential_id'          => $cred_id,
							'provider_repository_id' => $repo_id,
							'provider_repository_identity_source' => $id_source,
							'branch'                 => $branch,
							'subdirectory'           => $subdir,
							'deployment_policy'      => $policy,
						),
						array( 'connect', 'provider_repository_id' )
					);
					Component\AdminNotice::print(
						'error',
						'<p data-ran-booster-ui-notice-primary></p>',
						array(
							'id'         => 'ran-booster-connect-branch-dialog-error',
							'attributes' => array(
								'data-ran-booster-admin-mutation-error' => true,
								'hidden' => true,
							),
						)
					);
					ReleaseManagement\ReleaseManagementDisplay::render_transition_card(
						array(
							'tone'          => $dialog_tone,
							'current_icon'  => $is_theme ? 'site-frame' : 'blocks',
							'current_value' => $name,
							'current_meta'  => $working_copy
								/* translators: %s: version-control folder such as .git. */
								? sprintf( __( 'Working copy (%s)', 'ran-booster' ), $marker )
								: ( $is_theme ? __( 'Installed theme', 'ran-booster' ) : __( 'Installed plugin', 'ran-booster' ) ),
							'connector'     => $working_copy ? 'lock' : 'arrow',
							'target_icon'   => 'repo',
							'target_value'  => $target_title,
							'target_meta'   => $working_copy
								/* translators: %s: Git provider label. */
								? sprintf( __( '%s · Updates: Disabled', 'ran-booster' ), $provider_lbl )
								: $provider_lbl,
						)
					);
					?>
					<p><?php echo esc_html( $summary ); ?></p>
					<?php if ( ! $working_copy ) { ?>
						<label class="ran-booster-switch-confirmation__consent">
							<input type="checkbox" name="ran_booster[confirm_replace]" value="1" required data-ran-booster-connect-branch-consent="replace">
							<span><?php esc_html_e( 'I understand this will replace the installed files.', 'ran-booster' ); ?></span>
						</label>
					<?php } ?>
				</form>
			</div>
			<div class="ran-booster-switch-dialog__actions" data-ran-booster-dialog-footer>
				<button type="button" form="ran-booster-connect-branch-form" class="<?php echo esc_attr( $outline_class ); ?>" data-ran-booster-dialog-cancel><?php esc_html_e( 'Cancel', 'ran-booster' ); ?></button>
				<button type="submit" form="ran-booster-connect-branch-form" class="<?php echo esc_attr( $primary_class ); ?>" data-ran-booster-connect-branch-confirm data-ran-booster-busy-label="<?php esc_attr_e( 'Connecting…', 'ran-booster' ); ?>" data-ran-booster-busy-message="<?php esc_attr_e( 'Connecting. This can take a few seconds.', 'ran-booster' ); ?>"<?php echo $working_copy ? '' : ' disabled'; ?>><?php echo esc_html( $confirm_label ); ?></button>
			</div>
		</div>
		<?php
		return array(
			'status'  => 200,
			'headers' => array(),
			'html'    => (string) ob_get_clean(),
		);
	}

	private function installed_display_name( string $type, string $identifier ): string {
		if ( 'plugin' === $type ) {
			if ( ! function_exists( 'get_plugins' ) && ! function_exists( __NAMESPACE__ . '\\get_plugins' ) && defined( 'ABSPATH' ) && is_readable( ABSPATH . 'wp-admin/includes/plugin.php' ) ) {
				include_once ABSPATH . 'wp-admin/includes/plugin.php';
			}
			if ( function_exists( 'get_plugins' ) || function_exists( __NAMESPACE__ . '\\get_plugins' ) ) {
				$headers = get_plugins()[ $identifier ] ?? null;
				if ( is_array( $headers ) && is_string( $headers['Name'] ?? null ) && '' !== trim( $headers['Name'] ) ) {
					return trim( $headers['Name'] );
				}
			}
			return $identifier;
		}
		if ( function_exists( 'wp_get_theme' ) || function_exists( __NAMESPACE__ . '\\wp_get_theme' ) ) {
			$theme = wp_get_theme( $identifier );
			$name  = $theme->exists() && false === $theme->errors() ? $theme->get( 'Name' ) : '';
			if ( is_string( $name ) && '' !== trim( $name ) ) {
				return trim( $name );
			}
		}

		return $identifier;
	}

	private function working_copy_marker( string $type, string $identifier ): string {
		$folder = 'plugin' === $type
			? ( defined( 'WP_PLUGIN_DIR' ) ? rtrim( WP_PLUGIN_DIR, '/\\' ) . '/' . PackageDirectory::installed_slug( 'plugin', $identifier ) : '' )
			: ( function_exists( 'get_theme_root' ) ? rtrim( (string) get_theme_root( $identifier ), '/\\' ) . '/' . $identifier : '' );
		if ( '' !== $folder ) {
			foreach ( array( '.git', '.svn', '.hg', '.bzr' ) as $candidate ) {
				if ( file_exists( $folder . '/' . $candidate ) || is_link( $folder . '/' . $candidate ) ) {
					return $candidate;
				}
			}
		}

		return '.git';
	}

	/**
	 * Build an HTMX Direct Branch Switch confirmation Dialog response carrying HX-Retarget, HX-Reswap, and HX-Reselect.
	 *
	 * @internal
	 * @param array<string, mixed> $data
	 * @param array<string, mixed> $request
	 * @return array{status:int,headers:array<string,string>,html:string}
	 */
	public function build_branch_switch_dialog_htmx_response(
		array $data,
		string $action,
		string $package_type,
		string $identifier,
		array $request,
		string $confirmation_error = ''
	): array {
		$admin_url  = is_multisite() ? network_admin_url( 'admin.php' ) : admin_url( 'admin.php' );
		$action_url = add_query_arg(
			array(
				'page'    => 'ran-booster-' . $package_type . 's',
				'package' => rawurlencode( $identifier ),
			),
			$admin_url
		);
		$html       = $this->render_branch_switch_dialog_fragment(
			$data,
			array(
				'action'             => $action,
				'action_url'         => $action_url,
				'identifier_field'   => 'theme' === $package_type ? 'stylesheet' : 'file',
				'identifier'         => $identifier,
				'request'            => $request,
				'confirmation_error' => $confirmation_error,
			)
		);
		if ( '' === $html ) {
			return $this->build_branch_switch_error_htmx_response(
				400,
				array( 'message' => __( 'The target branch could not be verified. Refresh the page and try again.', 'ran-booster' ) )
			);
		}

		return array(
			'status'  => 200,
			'headers' => array(
				'HX-Retarget' => '#ran-booster-branch-switch-dialog-host',
				'HX-Reswap'   => 'innerHTML',
				'HX-Reselect' => '[data-ran-booster-branch-switch-dialog-fragment]',
			),
			'html'    => $html,
		);
	}

	/**
	 * Build a retargeted `#ran-booster-branch-switch-error` HTMX notice response for branch-switch blockers/failures.
	 *
	 * @internal
	 * @param array<string, mixed> $data
	 * @return array{status:int,headers:array<string,string>,html:string}
	 */
	public function build_branch_switch_error_htmx_response( int $status, array $data ): array {
		$error_html = self::resolve_branch_switch_error_html( $data );
		$allowed    = array(
			'a'    => array( 'href' => true ),
			'time' => array(
				'datetime'                    => true,
				'data-ran-booster-rate-limit' => true,
			),
		);
		$notice     = Component\AdminNotice::markup(
			'error',
			'<p data-ran-booster-branch-switch-error-message>' . wp_kses( $error_html, $allowed ) . '</p>',
			array(
				'id'         => 'ran-booster-branch-switch-error',
				'attributes' => array(
					'data-ran-booster-branch-switch-error' => true,
					'role'                                 => 'alert',
					'tabindex'                             => '-1',
				),
			)
		);

		return array(
			'status'  => in_array( $status, array( 400, 403, 409, 429 ), true ) ? $status : 400,
			'headers' => array(
				'HX-Retarget' => '#ran-booster-branch-switch-error',
				'HX-Reswap'   => 'outerHTML',
				'HX-Reselect' => '#ran-booster-branch-switch-error',
			),
			'html'    => $notice,
		);
	}

	/** @param array<string, mixed> $request */
	private function send_htmx_branch_switch_preflight( string $action, string $package_type, string $identifier, array $request ): never {
		$dispatch_request                 = $request;
		$dispatch_request['context']      = 'edit';
		$dispatch_request['package_type'] = $package_type;
		$result                           = $this->dispatch_branch_operation( 'switch_preflight', $dispatch_request, $identifier );
		$response                         = $result['success']
			? $this->build_branch_switch_dialog_htmx_response( $result['data'], $action, $package_type, $identifier, $request )
			: $this->build_branch_switch_error_htmx_response( $result['status'], $result['data'] );
		AdminHttpTransport::send_htmx_fragment( $response['status'], $response['html'], $response['headers'] );
	}

	public function handle_branch_switch_preflight(): void {
		$request  = $GLOBALS['_POST'] ?? null;
		$response = $this->process_branch_switch_preflight_htmx_request( is_array( $request ) ? $request : array() );
		AdminHttpTransport::send_htmx_fragment( $response['status'], $response['html'] );
	}

	/**
	 * Process an HTMX direct branch-to-branch switch preflight POST and return the Dialog or error fragment.
	 *
	 * @param array<string, mixed> $request
	 * @return array{status:int,html:string}
	 */
	public function process_branch_switch_preflight_htmx_request( array $request ): array {
		$package_type = is_string( $request['package_type'] ?? null ) ? sanitize_key( wp_unslash( $request['package_type'] ) ) : 'plugin';
		$required_cap = 'theme' === $package_type ? 'update_themes' : 'update_plugins';
		$nonce        = is_string( $request['nonce'] ?? null ) ? sanitize_text_field( wp_unslash( $request['nonce'] ) ) : '';
		if ( ! current_user_can( 'manage_options' )
			|| ! current_user_can( $required_cap )
			|| ! AdminHttpTransport::verify_nonce( $nonce, self::BRANCH_NONCE_ACTION ) ) {
			return array(
				'status' => 403,
				'html'   => '',
			);
		}
		$result = $this->dispatch_branch_operation( 'switch_preflight', $request );
		if ( ! $result['success'] ) {
			$reason = is_string( $result['data']['reason'] ?? null ) ? $result['data']['reason'] : '';
			if ( 'forbidden' === $reason || 'stale' === $reason ) {
				return array(
					'status' => 'stale' === $reason ? 409 : 403,
					'html'   => '',
				);
			}

			return array(
				'status' => 200,
				'html'   => '<div data-ran-booster-branch-switch-error-fragment>' . self::resolve_branch_switch_error_html( $result['data'] ) . '</div>',
			);
		}

		$html = $this->render_branch_switch_dialog_fragment( $result['data'] );
		if ( '' === $html ) {
			return array(
				'status' => 200,
				'html'   => '<div data-ran-booster-branch-switch-error-fragment>' . esc_html__( 'The target branch could not be verified. Refresh the page and try again.', 'ran-booster' ) . '</div>',
			);
		}

		return array(
			'status' => 200,
			'html'   => $html,
		);
	}

	/**
	 * Render the Direct Branch Switch modal confirmation fragment, optionally carrying a declarative HTMX confirm form.
	 *
	 * @param array<string, mixed> $data
	 * @param array{action:string,action_url:string,identifier_field:string,identifier:string,request:array<string,mixed>,confirmation_error:string}|null $form_context
	 */
	private function render_branch_switch_dialog_fragment( array $data, ?array $form_context = null ): string {
		$current_branch      = is_string( $data['current_branch'] ?? null ) ? trim( $data['current_branch'] ) : '';
		$target_branch       = is_string( $data['target_branch'] ?? null ) ? trim( $data['target_branch'] ) : '';
		$target_commit       = is_string( $data['commit'] ?? null ) ? trim( $data['commit'] ) : '';
		$confirm_nonce       = is_string( $data['confirm_nonce'] ?? null ) ? trim( $data['confirm_nonce'] ) : '';
		$target_subdirectory = is_string( $data['subdirectory'] ?? null ) ? trim( $data['subdirectory'] ) : '';
		$short_commit        = is_string( $data['short_commit'] ?? null ) && '' !== $data['short_commit']
			? $data['short_commit']
			: substr( $target_commit, 0, 7 );
		if ( '' === $target_branch || ! self::is_commit_sha( $target_commit ) || '' === $confirm_nonce ) {
			return '';
		}

		$resets_to_manual = true === ( $data['resets_to_manual'] ?? false );
		$subdir_unver     = true === ( $data['subdirectory_unverified'] ?? false );
		$dialog_tone      = 'mist';
		$notice_parts     = array( __( 'Changing the branch replaces the code, but it cannot roll back database changes. Have a recent database backup ready.', 'ran-booster' ) );
		if ( $resets_to_manual ) {
			$notice_parts[] = __( 'Existing repository Push-to-Deploy webhook configuration will not be changed.', 'ran-booster' );
		}
		$primary_class = Component\ButtonClasses::primary();
		$outline_class = Component\ButtonClasses::for( 'neutral', 'outline' );
		$current_label = '' !== $current_branch ? $current_branch : __( 'Repository default', 'ran-booster' );
		$target_label  = '' !== $short_commit ? sprintf( '%1$s @ %2$s', $target_branch, $short_commit ) : $target_branch;
		$has_form      = null !== $form_context;
		$repo_id       = is_string( $data['provider_repository_id'] ?? null ) ? $data['provider_repository_id'] : '';
		$form_req      = $has_form ? $form_context['request'] : array();
		$confirm_err   = $has_form ? trim( $form_context['confirmation_error'] ) : '';

		ob_start();
		?>
		<div
			data-ran-booster-branch-switch-dialog-fragment
			data-ran-booster-dialog-title="<?php esc_attr_e( 'Switch branch?', 'ran-booster' ); ?>"
			data-ran-booster-dialog-tone="<?php echo esc_attr( $dialog_tone ); ?>"
			data-target-branch="<?php echo esc_attr( $target_branch ); ?>"
			data-target-commit="<?php echo esc_attr( $target_commit ); ?>"
			data-target-subdirectory="<?php echo esc_attr( $target_subdirectory ); ?>"
			data-confirm-nonce="<?php echo esc_attr( $confirm_nonce ); ?>"
			data-resets-to-manual="<?php echo $resets_to_manual ? '1' : '0'; ?>"
		>
			<div class="ran-booster-switch-confirmation" data-ran-booster-dialog-body>
				<?php if ( $has_form ) { ?>
					<form
						id="ran-booster-branch-switch-confirm-form"
						method="post"
						action="<?php echo esc_url( $form_context['action_url'] ); ?>"
						hx-post="<?php echo esc_url( wp_make_link_relative( $form_context['action_url'] ) ); ?>"
						hx-target="#ran-booster-package-edit-region"
						hx-swap="none"
						hx-sync="this:drop"
						data-ran-booster-enhanced-mutation
						data-ran-booster-error-target="#ran-booster-package-mutation-error"
						data-ran-booster-suppresses-leave-guard
						data-ran-booster-branch-switch-confirm-form
					>
						<?php
						Component\NonceField::print( self::package_nonce_action( $form_context['action'], $form_context['identifier'] ) );
						$hidden_fields = array(
							'action'                 => $form_context['action'],
							$form_context['identifier_field'] => $form_context['identifier'],
							'provider'               => is_string( $form_req['provider'] ?? null ) ? sanitize_key( wp_unslash( $form_req['provider'] ) ) : '',
							'repository'             => is_string( $form_req['repository'] ?? null ) ? trim( wp_unslash( $form_req['repository'] ) ) : '',
							'credential_id'          => is_string( $form_req['credential_id'] ?? null ) ? sanitize_text_field( wp_unslash( $form_req['credential_id'] ) ) : '',
							'provider_repository_id' => $repo_id,
							'provider_repository_identity_source' => is_string( $form_req['provider_repository_identity_source'] ?? null ) ? sanitize_key( wp_unslash( $form_req['provider_repository_identity_source'] ) ) : 'manual',
							'branch'                 => $target_branch,
							'subdirectory'           => $target_subdirectory,
							'deployment_policy'      => is_string( $data['current_policy'] ?? null ) ? sanitize_key( $data['current_policy'] ) : DeploymentPolicy::MANUAL->value,
							'confirmed_branch'       => $target_branch,
							'confirmed_commit'       => $target_commit,
							'confirmed_subdirectory' => $target_subdirectory,
							'confirmed_branch_switch_nonce' => $confirm_nonce,
						);
						$double_fields = array( $form_context['identifier_field'], 'provider_repository_id' );
						foreach ( self::EXPECTED_PACKAGE_FIELDS as $expected_field ) {
							if ( is_string( $form_req[ $expected_field ] ?? null ) ) {
								$hidden_fields[ $expected_field ] = wp_unslash( $form_req[ $expected_field ] );
								$double_fields[]                  = $expected_field;
							}
						}
						self::render_hidden_inputs( $hidden_fields, $double_fields );
						Component\AdminNotice::print(
							'error',
							'<p data-ran-booster-ui-notice-primary>' . esc_html( $confirm_err ) . '</p>',
							array(
								'id'         => 'ran-booster-branch-switch-dialog-error',
								'attributes' => array(
									'data-ran-booster-admin-mutation-error' => true,
									'hidden' => '' === $confirm_err,
									'role'   => '' === $confirm_err ? null : 'alert',
								),
							)
						);
						?>
				<?php } ?>
				<?php
				ReleaseManagement\ReleaseManagementDisplay::render_transition_card(
					array(
						'tone'          => $dialog_tone,
						'current_icon'  => 'git-branch',
						'current_value' => $current_label,
						'current_meta'  => __( 'Current branch', 'ran-booster' ),
						'connector'     => 'arrow',
						'target_icon'   => 'git-branch',
						'target_value'  => $target_label,
						'target_meta'   => $resets_to_manual
							? __( 'Target branch · Updates: Manual', 'ran-booster' )
							: __( 'Target branch', 'ran-booster' ),
					)
				);
				?>
				<div class="ran-booster-switch-confirmation__changes">
					<h3><?php esc_html_e( 'What changes', 'ran-booster' ); ?></h3>
					<ul>
						<li><?php esc_html_e( 'Installs the selected branch immediately and replaces the current package files.', 'ran-booster' ); ?></li>
						<li>
							<?php
							echo esc_html(
								$resets_to_manual
									? __( 'Updates will be reset from Automatic to Manual so you can opt back in intentionally.', 'ran-booster' )
									: __( 'Updates remain set to Manual.', 'ran-booster' )
							);
							?>
						</li>
						<?php if ( $subdir_unver ) { ?>
							<li><?php esc_html_e( 'Booster could not verify the configured subdirectory ahead of time; it will be checked during deployment.', 'ran-booster' ); ?></li>
						<?php } ?>
					</ul>
				</div>
				<?php
				Component\AdminNotice::print_text(
					'info',
					implode( ' ', $notice_parts ),
					array(
						'classes'    => array( 'ran-booster-switch-confirmation__note' ),
						'attributes' => array( 'data-ran-booster-switch-notice' => true ),
					)
				);
				?>
				<label class="ran-booster-switch-confirmation__consent">
					<input type="checkbox"<?php echo $has_form ? ' name="ran_booster[confirm_branch_switch]" value="1" required' : ''; ?> data-ran-booster-switch-consent>
					<span><?php esc_html_e( 'I understand this will immediately replace the installed files with incoming branch code. Updates will be set to Manual.', 'ran-booster' ); ?></span>
				</label>
				<?php if ( $has_form ) { ?>
					</form>
				<?php } ?>
			</div>
			<div class="ran-booster-switch-dialog__actions" data-ran-booster-dialog-footer>
				<button type="button"<?php echo $has_form ? ' form="ran-booster-branch-switch-confirm-form"' : ''; ?> class="<?php echo esc_attr( $outline_class ); ?>" data-ran-booster-branch-switch-dialog-cancel><?php esc_html_e( 'Cancel', 'ran-booster' ); ?></button>
				<?php if ( $has_form ) { ?>
					<button type="submit" form="ran-booster-branch-switch-confirm-form" class="<?php echo esc_attr( $primary_class ); ?>" data-ran-booster-branch-switch-dialog-confirm data-ran-booster-busy-label="<?php esc_attr_e( 'Switching…', 'ran-booster' ); ?>" data-ran-booster-busy-message="<?php esc_attr_e( 'Switching to the selected branch. This can take a few seconds.', 'ran-booster' ); ?>" disabled><?php esc_html_e( 'Switch branch', 'ran-booster' ); ?></button>
				<?php } else { ?>
					<button type="button" class="<?php echo esc_attr( $primary_class ); ?>" data-ran-booster-branch-switch-dialog-confirm disabled><?php esc_html_e( 'Switch branch', 'ran-booster' ); ?></button>
				<?php } ?>
			</div>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Render branch picker list rows shared by no-JS and HTMX branch list flows.
	 *
	 * @param list<string> $branches
	 */
	public static function render_branch_picker_items_html( array $branches, string $default_branch, string $form_attr = '', bool $enhanced_buttons = false ): string {
		$items = '';
		foreach ( $branches as $branch_item ) {
			$is_default = '' !== $default_branch && hash_equals( $default_branch, $branch_item );
			$btn_attrs  = $enhanced_buttons
				? 'type="button"'
				: 'type="submit" name="ran_booster[select_branch]" value="' . esc_attr( $branch_item ) . '" formnovalidate' . $form_attr;
			$badge_html = $is_default
				? \RAN\Admin\Component\StatusBadge::for_intent( __( 'Default', 'ran-booster' ), 'none', array( 'class' => 'ran-booster-branch-picker__default' ) )
				: '';
			$items     .= '<li class="ran-booster-repository-picker__item-row ran-booster-branch-picker__row" data-ran-booster-branch-filter-text="' . esc_attr( strtolower( $branch_item ) ) . '">'
				. '<button ' . $btn_attrs
				. ' class="ran-booster-repository-picker__item ran-booster-branch-picker__item"'
				. ' data-ran-booster-branch-option="' . esc_attr( $branch_item ) . '">'
				. '<span class="ran-booster-repository-picker__repo ran-booster-branch-picker__name">'
				. '<code class="ran-booster-branch-picker__branch">' . esc_html( $branch_item ) . '</code>'
				. $badge_html
				. '</span></button></li>';
		}

		return $items;
	}

	/**
	 * Render a single HTMX HTML fragment for branch lookup or branch list outcomes.
	 *
	 * @internal
	 * @param array{success: bool, status: int, data: array<string, mixed>} $result
	 */
	public static function render_branch_htmx_response( string $operation, array $result ): string {
		$data            = $result['data'];
		$success         = $result['success'];
		$reason          = is_string( $data['reason'] ?? null ) ? $data['reason'] : '';
		$message         = is_string( $data['message'] ?? null ) ? trim( $data['message'] ) : '';
		$credential_link = ! $success ? ( $data['credential_link'] ?? null ) : null;
		$attrs           = array(
			'data-ran-booster-branch-response' => '1',
			'data-ran-booster-branch-ok'       => $success ? '1' : '0',
			'data-ran-booster-branch-op'       => $operation,
			'data-ran-booster-branch-reason'   => $reason,
		);

		if ( 'list' === $operation ) {
			$raw_branches = $success && is_array( $data['branches'] ?? null ) ? $data['branches'] : array();
			$branches     = array();
			foreach ( $raw_branches as $branch ) {
				if ( is_string( $branch ) && '' !== $branch ) {
					$branches[] = $branch;
				}
			}
			$default_branch = $success && is_string( $data['default_branch'] ?? null ) ? trim( $data['default_branch'] ) : '';
			$count          = count( $branches );
			if ( $success && '' === $message && 0 === $count ) {
				$message = __( 'No branches were returned for this repository. Type a branch name directly if needed.', 'ran-booster' );
			}
			if ( ! $success && '' === $message ) {
				$message = __( 'Branch list failed. Type a branch name directly or try again.', 'ran-booster' );
			}
			$status_html                                  = ProviderTabLinks::message_with_credential_link_html( $message, $credential_link );
			$attrs['data-ran-booster-branch-default']     = $default_branch;
			$attrs['data-ran-booster-branch-count']       = (string) $count;
			$attrs['data-ran-booster-branch-has-message'] = '' !== $message ? '1' : '0';
			if ( $success ) {
				$count_announcement = sprintf(
					/* translators: %d is the number of listed branches. */
					_n( '%d branch listed.', '%d branches listed.', $count, 'ran-booster' ),
					$count
				);
				$attrs['data-ran-booster-branch-announcement'] = '' !== $message ? $count_announcement . ' ' . $message : $count_announcement;
			} else {
				$attrs['data-ran-booster-branch-announcement'] = wp_strip_all_tags( $status_html );
			}
			$list_oob = '<ul id="ran-booster-branch-picker-list" class="ran-booster-repository-picker__list ran-booster-branch-picker__list" data-ran-booster-branch-picker-list hx-swap-oob="outerHTML"'
				. ( ( ! $success || 0 === $count ) ? ' hidden' : '' ) . '>'
				. self::render_branch_picker_items_html( $branches, $default_branch, '', true )
				. '</ul>';
			$body     = $status_html;
		} else {
			$branch_name = $success && is_string( $data['branch'] ?? null ) ? trim( $data['branch'] ) : '';
			if ( ! $success && '' === $message ) {
				$message = __( 'Branch lookup failed. Check your connection and try again.', 'ran-booster' );
			}
			$status_html                                   = ProviderTabLinks::message_with_credential_link_html( $message, $credential_link );
			$attrs['data-ran-booster-branch-name']         = $branch_name;
			$attrs['data-ran-booster-branch-announcement'] = wp_strip_all_tags( $status_html );
			$body     = $status_html;
			$list_oob = '';
		}

		$attr_html = '';
		foreach ( $attrs as $name => $value ) {
			$attr_html .= ' ' . $name . '="' . esc_attr( $value ) . '"';
		}

		return '<span' . $attr_html . '>' . $body . '</span>' . $list_oob;
	}

	private function handle_branch_ajax( string $operation ): void {
		$request      = $GLOBALS['_POST'] ?? null;
		$request      = is_array( $request ) ? $request : array();
		$context      = is_string( $request['context'] ?? null ) ? sanitize_key( wp_unslash( $request['context'] ) ) : 'create';
		$package_type = is_string( $request['package_type'] ?? null ) ? sanitize_key( wp_unslash( $request['package_type'] ) ) : 'plugin';
		$required_cap = 'edit' === $context
			? ( 'theme' === $package_type ? 'update_themes' : 'update_plugins' )
			: ( 'theme' === $package_type ? 'install_themes' : 'install_plugins' );
		if ( ! current_user_can( 'manage_options' ) || ! current_user_can( $required_cap ) ) {
			$result = self::branch_error( 403, 'forbidden', __( 'You do not have permission to check branches for this package.', 'ran-booster' ) );
		} else {
			$nonce  = is_string( $request['nonce'] ?? null ) ? sanitize_text_field( wp_unslash( $request['nonce'] ) ) : '';
			$result = '' === $nonce || false === wp_verify_nonce( $nonce, self::BRANCH_NONCE_ACTION )
				? self::branch_error( 403, 'invalid_nonce', __( 'Your session could not be verified. Refresh the page and try again.', 'ran-booster' ) )
				: $this->dispatch_branch_operation( $operation, $request );
		}

		AdminHttpTransport::send_htmx_ajax_html(
			$result['status'],
			self::render_branch_htmx_response( $operation, $result )
		);
	}

	/**
	 * Build a structured failure result for branch lookup, list, and switch-preflight operations.
	 *
	 * @param array<string, mixed> $extra
	 * @return array{success: false, status: int, data: array<string, mixed>}
	 */
	private static function branch_error( int $status, string $reason, string $message, array $extra = array() ): array {
		return array(
			'success' => false,
			'status'  => $status,
			'data'    => array(
				'reason'  => $reason,
				'message' => $message,
			) + $extra,
		);
	}

	private static function is_commit_sha( string $ref ): bool {
		return 1 === preg_match( '/\A(?:[a-f0-9]{40}|[a-f0-9]{64})\z/D', $ref );
	}

	/**
	 * List bounded branch names for a stored package by identity and source revision.
	 *
	 * @internal
	 * @return array{success: bool, status: int, data: array<string, mixed>}
	 */
	public function list_package_branches( string $type, string $identifier, int $revision ): array {
		if ( ! in_array( $type, array( 'plugin', 'theme' ), true ) || '' === trim( $identifier ) || $revision < 1 ) {
			return self::branch_error( 400, 'invalid_request', __( 'The branch list request is incomplete.', 'ran-booster' ) );
		}
		if ( ! current_user_can( 'manage_options' )
			|| ! current_user_can( 'plugin' === $type ? 'update_plugins' : 'update_themes' ) ) {
			return self::branch_error( 403, 'forbidden', __( 'You do not have permission to list branches for this package.', 'ran-booster' ) );
		}

		$package = $this->find_stored_package( $type, $identifier );
		if ( ! $package instanceof Package ) {
			return self::branch_error( 404, 'package_not_found', __( 'The managed package could not be found. Refresh the page and try again.', 'ran-booster' ) );
		}
		if ( $package->get_source_revision() !== $revision ) {
			return self::branch_error( 409, 'stale', __( 'Package settings changed before this request. Refresh the page and try again.', 'ran-booster' ) );
		}

		$credential_id = trim( $package->get_credential_id() );
		$repo_request  = array(
			'provider'               => (string) $package->get_provider_code(),
			'repository'             => trim( (string) $package->get_repository() ),
			'credential_id'          => $credential_id,
			'expected_credential_id' => $credential_id,
			'provider_repository_id' => (string) ( $package->get_provider_repository_id() ?? '' ),
		);

		return $this->execute_branch_operation( 'list', $type, $repo_request, $package );
	}

	/**
	 * Dispatch a read-only branch list, branch lookup, or branch-switch preflight request.
	 *
	 * @internal
	 * @param array<string, mixed> $request
	 * @return array{success: bool, status: int, data: array<string, mixed>}
	 */
	public function dispatch_branch_operation( string $operation, array $request, ?string $verified_identifier = null ): array {
		if ( ! in_array( $operation, array( 'list', 'lookup', 'switch_preflight' ), true ) ) {
			return self::branch_error( 400, 'invalid_request', __( 'Unknown branch operation.', 'ran-booster' ) );
		}

		$context      = is_string( $request['context'] ?? null ) ? sanitize_key( wp_unslash( $request['context'] ) ) : 'create';
		$package_type = is_string( $request['package_type'] ?? null ) ? sanitize_key( wp_unslash( $request['package_type'] ) ) : 'plugin';
		if ( ! in_array( $context, array( 'create', 'edit' ), true )
			|| ! in_array( $package_type, array( 'plugin', 'theme' ), true )
			|| ( 'switch_preflight' === $operation && 'edit' !== $context ) ) {
			return self::branch_error( 400, 'invalid_request', __( 'The branch request context is invalid.', 'ran-booster' ) );
		}

		$required_cap = 'create' === $context
			? ( 'plugin' === $package_type ? 'install_plugins' : 'install_themes' )
			: ( 'plugin' === $package_type ? 'update_plugins' : 'update_themes' );
		if ( ! current_user_can( 'manage_options' ) || ! current_user_can( $required_cap ) ) {
			return self::branch_error( 403, 'forbidden', __( 'You do not have permission to inspect branches for this package.', 'ran-booster' ) );
		}

		$stored_package = null;
		if ( 'edit' === $context ) {
			$identifier_key = 'plugin' === $package_type ? 'file' : 'stylesheet';
			$identifier     = null !== $verified_identifier
				? $verified_identifier
				: ( is_string( $request[ $identifier_key ] ?? null )
					? trim( wp_unslash( $request[ $identifier_key ] ) )
					: ( is_string( $request['package'] ?? null ) ? trim( wp_unslash( $request['package'] ) ) : '' ) );
			if ( '' === $identifier ) {
				return self::branch_error( 400, 'invalid_request', __( 'The managed package identifier is required.', 'ran-booster' ) );
			}
			$stored_package = $this->find_stored_package( $package_type, $identifier );
			if ( ! $stored_package instanceof Package ) {
				return self::branch_error( 404, 'package_not_found', __( 'The managed package could not be found. Refresh the page and try again.', 'ran-booster' ) );
			}
			if ( isset( $request['expected_source_revision'] ) && '' !== $request['expected_source_revision'] ) {
				$raw_revision    = $request['expected_source_revision'];
				$parsed_revision = false;
				if ( is_int( $raw_revision ) ) {
					$parsed_revision = $raw_revision;
				} elseif ( is_string( $raw_revision ) ) {
					$expected_revision = wp_unslash( $raw_revision );
					$parsed_revision   = 1 === preg_match( '/\A[1-9][0-9]*\z/D', $expected_revision )
						? filter_var( $expected_revision, FILTER_VALIDATE_INT )
						: false;
				}

				if ( false === $parsed_revision || $parsed_revision < 1 || $parsed_revision !== $stored_package->get_source_revision() ) {
					return self::branch_error( 409, 'stale', __( 'Package settings changed before this request. Refresh the page and try again.', 'ran-booster' ) );
				}
			}
			if ( 'switch_preflight' === $operation && PackageSource::BRANCH !== $stored_package->get_source() ) {
				return self::branch_error( 409, 'source_changed', __( 'This package is no longer managed from a branch. Refresh the page and try again.', 'ran-booster' ) );
			}
		}

		$repo_request = $this->normalize_branch_repo_request( $request, $stored_package );
		if ( PackageRepositoryRequestResolver::chooses_credential( $repo_request, $stored_package )
			&& ! CredentialAuthority::held() ) {
			return self::branch_error( 403, 'credential_authority_missing', __( 'You do not have permission to choose a repository credential.', 'ran-booster' ) );
		}

		return $this->execute_branch_operation( $operation, $package_type, $repo_request, $stored_package );
	}

	/**
	 * Build a normalized repository request array for branch operations without spoofing credential authority.
	 *
	 * @param array<string, mixed> $request
	 * @return array<string, mixed>
	 */
	private function normalize_branch_repo_request( array $request, ?Package $stored_package ): array {
		$repo_request = $request;
		if ( ! $stored_package instanceof Package ) {
			return $repo_request;
		}

		$provider_supplied   = is_string( $request['provider'] ?? null ) && '' !== trim( wp_unslash( $request['provider'] ) );
		$repository_supplied = is_string( $request['repository'] ?? null ) && '' !== trim( wp_unslash( $request['repository'] ) );
		$cred_supplied       = array_key_exists( 'credential_id', $request );

		if ( ! $provider_supplied ) {
			$repo_request['provider'] = (string) $stored_package->get_provider_code();
		}
		if ( ! $repository_supplied ) {
			$repo_request['repository'] = (string) $stored_package->get_repository();
		}
		if ( ! $cred_supplied && ! $provider_supplied && ! $repository_supplied ) {
			$stored_cred                            = trim( $stored_package->get_credential_id() );
			$repo_request['credential_id']          = $stored_cred;
			$repo_request['expected_credential_id'] = $stored_cred;
		}
		$stored_repo_id = (string) ( $stored_package->get_provider_repository_id() ?? '' );
		if ( '' !== $stored_repo_id ) {
			// Managed Edit branch operations always bind to the stored package's verified repository identity.
			$repo_request['provider_repository_id'] = $stored_repo_id;
		} else {
			unset( $repo_request['provider_repository_id'] );
		}
		if ( ! array_key_exists( 'subdirectory', $repo_request ) ) {
			$repo_request['subdirectory'] = (string) $stored_package->get_subdirectory();
		}
		if ( ! array_key_exists( 'deployment_policy', $repo_request ) ) {
			$repo_request['deployment_policy'] = $stored_package->get_deployment_policy()->value;
		}

		return $repo_request;
	}

	/**
	 * Execute a validated branch list, lookup, or switch preflight against the provider.
	 *
	 * @param array<string, mixed> $repo_request
	 * @return array{success: bool, status: int, data: array<string, mixed>}
	 */
	private function execute_branch_operation( string $operation, string $package_type, array $repo_request, ?Package $stored_package ): array {
		$provider_code = is_string( $repo_request['provider'] ?? null ) ? sanitize_key( wp_unslash( $repo_request['provider'] ) ) : '';
		$repository    = is_string( $repo_request['repository'] ?? null ) ? trim( wp_unslash( $repo_request['repository'] ) ) : '';
		if ( '' === $provider_code ) {
			return self::branch_error( 400, 'provider_unavailable', __( 'Choose a Git provider first.', 'ran-booster' ) );
		}
		if ( '' === $repository || ! str_contains( $repository, '/' ) ) {
			return self::branch_error( 400, 'invalid_repository', __( 'Enter a repository in owner/repo format first.', 'ran-booster' ) );
		}

		$branch = is_string( $repo_request['branch'] ?? null ) ? trim( wp_unslash( $repo_request['branch'] ) ) : '';
		if ( in_array( $operation, array( 'lookup', 'switch_preflight' ), true ) && '' !== $branch ) {
			if ( ! GitReferenceSyntax::is_valid_named_reference( $branch ) ) {
				return self::branch_error( 400, 'invalid_branch', __( 'Enter a valid branch name.', 'ran-booster' ) );
			}
			try {
				CredentialShapedRef::assert_safe( $branch );
			} catch ( CredentialShapedRef ) {
				return self::branch_error( 400, 'credential_shaped_ref', __( 'This branch name resembles a credential and cannot be used. Rename the branch in the repository.', 'ran-booster' ) );
			}
		}

		if ( 'switch_preflight' === $operation && $stored_package instanceof Package ) {
			$blocker = $this->branch_switch_blocker( $package_type, $stored_package, $repo_request );
			if ( null !== $blocker ) {
				return $blocker;
			}
		}

		$provider_label          = $this->providers?->metadata()[ $provider_code ]->label ?? '';
		$lookup_profile          = $this->trusted_public_lookup_profile( $repo_request, $stored_package );
		$anonymous               = PackageRepositoryRequestResolver::anonymous_lookup( $repo_request ) && null === $lookup_profile;
		$requested_credential_id = is_string( $repo_request['credential_id'] ?? null ) ? trim( wp_unslash( $repo_request['credential_id'] ) ) : '';
		$effective_credential_id = '' !== $requested_credential_id
			? $requested_credential_id
			: ( $lookup_profile['profile_id'] ?? '' );
		if ( $anonymous ) {
			$cooldown_until = AnonymousLookupCooldown::until( $provider_code );
			if ( null !== $cooldown_until ) {
				$rate_limit = array(
					'provider' => $provider_label,
					'retry_at' => $cooldown_until,
				);
				$suffix     = __( 'Or choose a dedicated lookup credential in provider settings.', 'ran-booster' );
				return self::branch_error(
					429,
					'lookup_rate_limited',
					trim( ProviderFailure::rate_limit_message( $rate_limit ) . ' ' . $suffix ),
					array(
						'rate_limit'     => $rate_limit,
						'message_suffix' => $suffix,
					)
				);
			}
		}

		$resolver = $this->resolver();
		if ( null === $resolver ) {
			return self::branch_error( 503, 'service_unavailable', __( 'Booster could not verify the repository right now. Try again later.', 'ran-booster' ) );
		}

		// Branch listing and lookup do not require Automatic webhook capability even if the edit form currently holds Automatic.
		$lookup_request = $repo_request;
		if ( DeploymentPolicy::AUTOMATIC->value === ( $lookup_request['deployment_policy'] ?? null ) ) {
			$lookup_request['deployment_policy'] = DeploymentPolicy::MANUAL->value;
		}

		try {
			if ( 'list' === $operation ) {
				$listed = $resolver->list_branches( $lookup_request, $lookup_profile );
				return array(
					'success' => true,
					'status'  => 200,
					'data'    => array(
						'provider'               => $listed['provider'],
						'repository'             => $listed['repository'],
						'provider_repository_id' => $listed['provider_repository_id'],
						'branches'               => $listed['branches'],
						'default_branch'         => $listed['default_branch'],
						'partial'                => $listed['partial'],
						'partial_reason'         => $listed['partial_reason'],
						'message'                => $this->branch_list_partial_message( $listed['partial_reason'], $provider_label ),
					),
				);
			}

			$resolved       = $resolver->resolve_branch( $lookup_request, $lookup_profile );
			$resolved_name  = is_string( $resolved['branch'] ?? null ) ? trim( $resolved['branch'] ) : '';
			$resolved_ref   = is_string( $resolved['resolved_ref'] ?? null ) ? trim( $resolved['resolved_ref'] ) : '';
			$default_branch = is_string( $resolved['repository_default_branch'] ?? null ) ? trim( $resolved['repository_default_branch'] ) : '';
			$repo_id        = is_string( $resolved['provider_repository_id'] ?? null ) ? $resolved['provider_repository_id'] : '';
			$short_commit   = substr( $resolved_ref, 0, 7 );
			$is_default     = '' === $branch || ( '' !== $default_branch && hash_equals( $default_branch, $resolved_name ) );

			if ( 'lookup' === $operation ) {
				return array(
					'success' => true,
					'status'  => 200,
					'data'    => array(
						'branch'                 => $resolved_name,
						'commit'                 => $resolved_ref,
						'short_commit'           => $short_commit,
						'default_branch'         => $default_branch,
						'is_default'             => $is_default,
						'provider_repository_id' => $repo_id,
						'message'                => $this->branch_lookup_message( $resolved_name, $short_commit, $is_default ),
					),
				);
			}

			// switch_preflight on Branch-managed Edit.
			if ( ! $stored_package instanceof Package ) {
				return self::branch_error( 400, 'invalid_request', __( 'The managed package could not be verified.', 'ran-booster' ) );
			}

			$saved_branch = trim( (string) $stored_package->get_branch() );
			if ( $resolved_name === $saved_branch ) {
				return self::branch_error( 400, 'same_branch', __( 'Choose a different branch to switch to.', 'ran-booster' ) );
			}

			if ( ! self::is_commit_sha( $resolved_ref ) ) {
				return self::branch_error( 502, 'unable_to_check', __( 'The target branch commit could not be verified. Try again later.', 'ran-booster' ) );
			}

			$subdirectory  = is_string( $resolved['subdirectory'] ?? null ) ? trim( wp_unslash( $resolved['subdirectory'] ) ) : '';
			$subdir_status = $this->inspect_branch_subdirectory(
				$provider_code,
				$repo_id,
				is_string( $resolved['repository'] ?? null ) ? $resolved['repository'] : $repository,
				$subdirectory,
				$resolved_ref,
				$resolved,
				$lookup_profile,
				'branch_switch_preflight',
				'branch switch preflight subdirectory check failed'
			);
			if ( 'missing' === $subdir_status ) {
				return self::branch_error( 400, 'subdirectory_unavailable', __( 'The selected branch is accessible, but Booster could not find the configured subdirectory. Check the path and try again.', 'ran-booster' ) );
			}
			$subdirectory_unverified = 'unverified' === $subdir_status;

			$current_policy   = is_string( $repo_request['deployment_policy'] ?? null ) && '' !== $repo_request['deployment_policy']
				? sanitize_key( wp_unslash( $repo_request['deployment_policy'] ) )
				: $stored_package->get_deployment_policy()->value;
			$resets_to_manual = DeploymentPolicy::AUTOMATIC->value === $current_policy;
			$confirm_nonce    = wp_create_nonce(
				self::branch_switch_confirm_nonce_action(
					$package_type,
					(string) $stored_package->get_identifier(),
					$stored_package->get_source_revision(),
					$repo_id,
					$resolved_name,
					$subdirectory,
					$resolved_ref
				)
			);

			return array(
				'success' => true,
				'status'  => 200,
				'data'    => array(
					'current_branch'          => $saved_branch,
					'target_branch'           => $resolved_name,
					'commit'                  => $resolved_ref,
					'short_commit'            => $short_commit,
					'default_branch'          => $default_branch,
					'is_default'              => $is_default,
					'subdirectory'            => $subdirectory,
					'subdirectory_unverified' => $subdirectory_unverified,
					'current_policy'          => $current_policy,
					'resets_to_manual'        => $resets_to_manual,
					'provider_repository_id'  => $repo_id,
					'confirm_nonce'           => $confirm_nonce,
				),
			);
		} catch ( Throwable $failure ) {
			$this->log_branch_exception( 'branch tool provider request failed', $failure, 'branch_' . $operation, 'branch_tool', $provider_code );
			return $this->classify_branch_failure( $failure, $operation, $provider_code, $provider_label, $anonymous, $effective_credential_id );
		}
	}

	/**
	 * Check whether a non-empty subdirectory exists at a verified branch commit when the provider supports path inspection.
	 *
	 * @param array<string, mixed>      $resolved
	 * @param array{profile_id: string}|null $lookup_profile
	 * @return 'ok'|'missing'|'unverified'
	 */
	private function inspect_branch_subdirectory(
		string $provider_code,
		string $repo_id,
		string $repository,
		string $subdirectory,
		string $resolved_ref,
		array $resolved,
		?array $lookup_profile,
		string $operation,
		string $log_message
	): string {
		if ( '' === $subdirectory || '' === $repo_id || null === $this->providers ) {
			return 'ok';
		}
		$provider_instance = $this->providers->all()[ $provider_code ] ?? null;
		if ( ! $provider_instance instanceof RepositoryPathInspector ) {
			return 'ok';
		}
		$inspect_cred     = is_string( $resolved['credential_id'] ?? null ) && '' !== $resolved['credential_id']
			? $resolved['credential_id']
			: ( $lookup_profile['profile_id'] ?? null );
		$resolved_private = $resolved['private'] ?? '0';
		$ref_target       = new RepositoryReference( $repository, $repo_id, '1' === $resolved_private, $inspect_cred );
		try {
			return $provider_instance->repository_path_exists( $ref_target, $resolved_ref, $subdirectory ) ? 'ok' : 'missing';
		} catch ( Throwable $failure ) {
			$this->log_branch_exception( $log_message, $failure, $operation, 'subdirectory_check', $provider_code );
			return 'unverified';
		}
	}

	/**
	 * Build the signed nonce action binding a branch switch confirmation to the exact reviewed target tuple.
	 *
	 * @internal
	 */
	public static function branch_switch_confirm_nonce_action(
		string $package_type,
		string $identifier,
		int $source_revision,
		string $provider_repository_id,
		string $target_branch,
		string $subdirectory,
		string $commit
	): string {
		return 'ran-booster-branch-switch-confirm|' . hash(
			'sha256',
			http_build_query(
				array(
					$package_type,
					$identifier,
					(string) $source_revision,
					$provider_repository_id,
					$target_branch,
					$subdirectory,
					$commit,
				),
				'',
				'&',
				PHP_QUERY_RFC3986
			)
		);
	}

	/**
	 * Enforce explicit consent and signed commit-bound preflight verification on every branch-changing Edit submit.
	 *
	 * @param array<string, mixed> $request Resolved edit request.
	 */
	private function verify_branch_switch_confirmation(
		Dashboard $dashboard,
		string $action,
		string $package_type,
		Package $stored_package,
		array $request,
		string $submitted_policy
	): ?string {
		$result_key    = 'edit:' . $package_type;
		$identifier    = (string) $stored_package->get_identifier();
		$revision      = $stored_package->get_source_revision();
		$saved_branch  = trim( (string) $stored_package->get_branch() );
		$target_branch = is_string( $request['branch'] ?? null ) ? trim( $request['branch'] ) : '';
		$resolved_ref  = is_string( $request['resolved_ref'] ?? null ) ? trim( $request['resolved_ref'] ) : '';
		$repo_id       = is_string( $request['provider_repository_id'] ?? null ) ? $request['provider_repository_id'] : '';
		$subdirectory  = is_string( $request['subdirectory'] ?? null ) ? trim( wp_unslash( $request['subdirectory'] ) ) : '';
		$provider_code = is_string( $request['provider'] ?? null ) ? sanitize_key( $request['provider'] ) : (string) $stored_package->get_provider_code();

		$fail_switch_error = function ( int $status, array $data, string $error_code, string $message ) use ( $result_key, $dashboard, $action ): null {
			if ( self::is_scoped_edit_htmx_request( $action ) ) {
				if ( self::is_branch_switch_dialog_submit() ) {
					$dashboard->add_message( new WP_Error( $error_code, $message, self::failure_feedback( $action ) ) );
					$this->fail_scoped_edit_htmx( $dashboard, $action, $status );
				}
				$response = $this->build_branch_switch_error_htmx_response( $status, $data );
				AdminHttpTransport::send_htmx_fragment( $response['status'], $response['html'], $response['headers'] );
			}
			status_header( $status );
			self::record_branch_field_result(
				$result_key,
				array(
					'mode'    => 'switch_error',
					'success' => false,
					'status'  => $status,
					'data'    => $data,
				)
			);
			$dashboard->add_message( new WP_Error( $error_code, $message, self::failure_feedback( $action ) ) );
			return null;
		};

		if ( ! self::is_commit_sha( $resolved_ref ) || '' === $repo_id ) {
			$message = __( 'Booster could not verify the target branch commit. No package was installed and no package settings were changed.', 'ran-booster' );
			return $fail_switch_error(
				400,
				array(
					'reason'  => 'unable_to_check',
					'message' => $message,
				),
				'ran_booster_branch_switch_unverified',
				$message
			);
		}

		$blocker_request                      = $request;
		$blocker_request['deployment_policy'] = '' !== $submitted_policy ? $submitted_policy : $stored_package->get_deployment_policy()->value;
		$blocker                              = $this->branch_switch_blocker( $package_type, $stored_package, $blocker_request );
		if ( null !== $blocker ) {
			return $fail_switch_error(
				$blocker['status'],
				$blocker['data'],
				'ran_booster_branch_switch_' . ( is_string( $blocker['data']['reason'] ?? null ) ? $blocker['data']['reason'] : 'blocked' ),
				is_string( $blocker['data']['message'] ?? null ) ? $blocker['data']['message'] : __( 'The branch switch cannot proceed right now.', 'ran-booster' )
			);
		}

		$subdir_status = $this->inspect_branch_subdirectory(
			$provider_code,
			$repo_id,
			is_string( $request['repository'] ?? null ) ? $request['repository'] : (string) $stored_package->get_repository(),
			$subdirectory,
			$resolved_ref,
			$request,
			$this->trusted_public_lookup_profile( $request, $stored_package ),
			$action,
			'branch switch confirmation subdirectory check failed'
		);
		if ( 'missing' === $subdir_status ) {
			$message = __( 'The selected branch is accessible, but Booster could not find the configured subdirectory. Check the path and try again.', 'ran-booster' );
			return $fail_switch_error(
				400,
				array(
					'reason'  => 'subdirectory_unavailable',
					'message' => $message,
				),
				'ran_booster_branch_switch_subdirectory_unavailable',
				$message
			);
		}

		$fresh_nonce   = wp_create_nonce(
			self::branch_switch_confirm_nonce_action(
				$package_type,
				$identifier,
				$revision,
				$repo_id,
				$target_branch,
				$subdirectory,
				$resolved_ref
			)
		);
		$fresh_confirm = array(
			'current_branch'          => $saved_branch,
			'target_branch'           => $target_branch,
			'commit'                  => $resolved_ref,
			'short_commit'            => substr( $resolved_ref, 0, 7 ),
			'subdirectory'            => $subdirectory,
			'subdirectory_unverified' => 'unverified' === $subdir_status,
			'current_policy'          => $submitted_policy,
			'resets_to_manual'        => DeploymentPolicy::AUTOMATIC->value === $submitted_policy,
			'provider_repository_id'  => $repo_id,
			'confirm_nonce'           => $fresh_nonce,
		);

		$fail_switch_confirm = function ( string $error_code, string $message, bool $initial_prompt = false ) use ( $result_key, $fresh_confirm, $dashboard, $action, $package_type, $identifier, $request, $submitted_policy ): null {
			if ( self::is_scoped_edit_htmx_request( $action ) ) {
				$dialog_request                      = $request;
				$dialog_request['deployment_policy'] = $submitted_policy;
				$response                            = $this->build_branch_switch_dialog_htmx_response(
					$fresh_confirm,
					$action,
					$package_type,
					$identifier,
					$dialog_request,
					$initial_prompt ? '' : $message
				);
				AdminHttpTransport::send_htmx_fragment( $response['status'], $response['html'], $response['headers'] );
			}
			status_header( 400 );
			self::record_branch_field_result(
				$result_key,
				array(
					'mode'    => 'switch_confirm',
					'success' => true,
					'status'  => 200,
					'data'    => $fresh_confirm + array( 'confirmation_error' => $message ),
				)
			);
			$dashboard->add_message( new WP_Error( $error_code, $message, self::failure_feedback( $action ) ) );
			return null;
		};

		$confirmed_flag         = $this->enabled( $request, 'confirm_branch_switch' );
		$confirmed_branch       = is_string( $request['confirmed_branch'] ?? null ) ? trim( wp_unslash( $request['confirmed_branch'] ) ) : '';
		$confirmed_commit       = is_string( $request['confirmed_commit'] ?? null ) ? trim( wp_unslash( $request['confirmed_commit'] ) ) : '';
		$confirmed_subdirectory = is_string( $request['confirmed_subdirectory'] ?? null ) ? trim( wp_unslash( $request['confirmed_subdirectory'] ) ) : '';
		$confirmed_nonce        = is_string( $request['confirmed_branch_switch_nonce'] ?? null ) ? sanitize_text_field( wp_unslash( $request['confirmed_branch_switch_nonce'] ) ) : '';

		if ( ! $confirmed_flag || '' === $confirmed_commit || '' === $confirmed_nonce ) {
			return $fail_switch_confirm(
				'ran_booster_branch_switch_not_confirmed',
				__( 'Confirm the branch switch before Booster replaces the installed files. No package was installed and no settings were changed.', 'ran-booster' ),
				! $confirmed_flag && '' === $confirmed_commit && '' === $confirmed_nonce
			);
		}

		$valid_commit_syntax = self::is_commit_sha( $confirmed_commit );
		$expected_action     = $valid_commit_syntax
			? self::branch_switch_confirm_nonce_action(
				$package_type,
				$identifier,
				$revision,
				$repo_id,
				$confirmed_branch,
				$confirmed_subdirectory,
				$confirmed_commit
			)
			: '';
		if ( ! $valid_commit_syntax
			|| $confirmed_branch !== $target_branch
			|| $confirmed_subdirectory !== $subdirectory
			|| '' === $expected_action
			|| false === wp_verify_nonce( $confirmed_nonce, $expected_action ) ) {
			return $fail_switch_confirm(
				'ran_booster_branch_switch_confirmation_invalid',
				__( 'The branch switch confirmation expired or no longer matches the current package settings. Review the branch details and confirm again.', 'ran-booster' )
			);
		}

		if ( ! hash_equals( $confirmed_commit, $resolved_ref ) ) {
			return $fail_switch_confirm(
				'ran_booster_branch_switch_commit_moved',
				__( 'The target branch moved to a different commit since you reviewed it. Review the updated commit and confirm again.', 'ran-booster' )
			);
		}

		return $confirmed_commit;
	}

	/**
	 * @param array<string, mixed> $repo_request
	 * @return array{success: false, status: int, data: array<string, mixed>}|null
	 */
	private function branch_switch_blocker( string $package_type, Package $stored_package, array $repo_request ): ?array {
		$policy = is_string( $repo_request['deployment_policy'] ?? null ) && '' !== $repo_request['deployment_policy']
			? sanitize_key( wp_unslash( $repo_request['deployment_policy'] ) )
			: $stored_package->get_deployment_policy()->value;
		if ( DeploymentPolicy::DISABLED->value === $policy ) {
			return self::branch_error( 400, 'policy_disabled', __( 'Updates are set to Disabled, so the new branch cannot be installed. Change Updates to Manual or Automatic to install another branch.', 'ran-booster' ) );
		}
		$provider_code = is_string( $repo_request['provider'] ?? null ) && '' !== trim( wp_unslash( $repo_request['provider'] ) )
			? sanitize_key( wp_unslash( $repo_request['provider'] ) )
			: (string) $stored_package->get_provider_code();
		$provider_meta = '' !== $provider_code ? ( $this->providers?->metadata()[ $provider_code ] ?? null ) : null;
		if ( null === $provider_meta || 2 !== $provider_meta->archive_api_version ) {
			return self::branch_error( 400, 'provider_unavailable', WebhookDisplayModel::link_sentence( self::branch_switch_blocker_template( 'provider_unavailable' ), null, false ) );
		}
		if ( PackageSourceGate::pauses( PackageSource::BRANCH, fresh: true ) ) {
			return self::branch_error( 409, 'source_paused', WebhookDisplayModel::link_sentence( self::branch_switch_blocker_template( 'source_paused' ), null, false ) );
		}
		if ( $this->is_package_working_copy( $package_type, (string) $stored_package->get_identifier() ) ) {
			return self::branch_error( 409, 'working_copy', __( 'Booster will not overwrite a local Git working copy.', 'ran-booster' ) );
		}
		if ( isset( $GLOBALS['wpdb'] ) ) {
			try {
				if ( ( new WordPressUpdaterLock() )->is_occupied() ) {
					return self::branch_error( 409, 'lock_unavailable', __( 'Another WordPress update is currently running. Wait for it to finish and try again.', 'ran-booster' ) );
				}
			} catch ( Throwable $failure ) {
				$this->log_branch_exception( 'branch switch updater lock check failed', $failure, 'branch_switch', 'updater_lock_check' );
				return self::branch_error( 409, 'branch_switch_unavailable', __( 'Booster could not verify whether another update is running. Try again shortly.', 'ran-booster' ) );
			}
		}

		return null;
	}

	/**
	 * Render a branch-switch preflight error as escaped HTML with one inline capability-gated link
	 * for actionable blockers (`source_paused`, `provider_unavailable`), falling back to credential links.
	 *
	 * @internal
	 * @param array<string, mixed> $data
	 */
	public static function branch_switch_error_html( array $data ): string {
		$message = is_string( $data['message'] ?? null ) ? trim( $data['message'] ) : '';
		if ( '' === $message ) {
			return '';
		}
		$reason   = is_string( $data['reason'] ?? null ) ? $data['reason'] : '';
		$template = self::branch_switch_blocker_template( $reason );
		if ( '' !== $template && WebhookDisplayModel::link_sentence( $template, null, false ) === $message ) {
			$url = 'source_paused' === $reason
				? ( current_user_can( 'manage_options' ) ? AdminRoutes::admin_url( 'admin.php?page=ran-booster-settings#ran-booster-general-branch_sources' ) : null )
				: ( current_user_can( is_multisite() ? 'manage_network_plugins' : 'activate_plugins' ) ? AdminRoutes::admin_url( 'plugins.php' ) : null );
			return WebhookDisplayModel::link_sentence( $template, $url, true, false );
		}

		return ProviderTabLinks::message_with_credential_link_html( $message, $data['credential_link'] ?? null );
	}

	private static function branch_switch_blocker_template( string $reason ): string {
		return match ( $reason ) {
			/* translators: 1: opening link tag to branch source Settings, or empty string; 2: closing link tag, or empty string. */
			'source_paused'        => __( 'Updates are paused by a %1$ssite setting%2$s. No files can be changed until branch sources are resumed.', 'ran-booster' ),
			/* translators: 1: opening link tag to WordPress Plugins, or empty string; 2: closing link tag, or empty string. */
			'provider_unavailable' => __( 'This Git provider does not support commit-pinned branch switching. Update the %1$sprovider plugin%2$s to a compatible version and try again.', 'ran-booster' ),
			default                => '',
		};
	}

	private function log_branch_exception( string $message, Throwable $failure, string $operation, string $step, string $provider = '' ): void {
		\RAN\Logging\BoosterLogger::log_exception(
			$message,
			$failure,
			array_filter(
				array(
					'operation' => $operation,
					'provider'  => $provider,
					'step'      => $step,
				)
			)
		);
	}

	private function is_package_working_copy( string $package_type, string $identifier ): bool {
		if ( '' === $identifier ) {
			return false;
		}
		if ( 'plugin' === $package_type ) {
			if ( ! defined( 'WP_PLUGIN_DIR' ) ) {
				return false;
			}
			$slug = PackageDirectory::installed_slug( 'plugin', $identifier );
			return '' !== $slug && TargetWorkingCopy::is_working_copy( rtrim( WP_PLUGIN_DIR, '/\\' ) . '/' . $slug );
		}
		if ( ! function_exists( 'get_theme_root' ) ) {
			return false;
		}
		$root = get_theme_root( $identifier );
		return is_string( $root ) && '' !== $root && TargetWorkingCopy::is_working_copy( rtrim( $root, '/\\' ) . '/' . $identifier );
	}

	/**
	 * Handle a no-JS branch lookup, list, row selection, or branch switch confirmation POST.
	 *
	 * @param array<string, mixed> $request
	 */
	private function handle_no_js_branch_action( string $context, string $package_type, array $request, ?string $verified_identifier = null ): bool {
		$result_key   = $context . ':' . $package_type;
		$select       = is_string( $request['select_branch'] ?? null ) ? trim( wp_unslash( $request['select_branch'] ) ) : '';
		$do_list      = $this->enabled( $request, 'branch_list' );
		$do_lookup    = $this->enabled( $request, 'branch_lookup' );
		$do_switch    = 'edit' === $context && $this->enabled( $request, 'switch_branch' );
		$do_cancel    = 'edit' === $context && $this->enabled( $request, 'cancel_branch_switch' );
		$filter_query = is_string( $request['branch_filter'] ?? null ) ? trim( wp_unslash( $request['branch_filter'] ) ) : '';

		if ( '' === $select && ! $do_list && ! $do_lookup && ! $do_switch && ! $do_cancel ) {
			return false;
		}

		if ( $do_cancel ) {
			self::record_branch_field_result( $result_key, null );
			return true;
		}

		if ( '' !== $select ) {
			self::record_branch_field_result(
				$result_key,
				GitReferenceSyntax::is_valid_named_reference( $select )
					? array(
						'mode'            => 'selected',
						'success'         => true,
						'status'          => 200,
						'selected_branch' => $select,
						'data'            => array(
							'branch'  => $select,
							'message' => sprintf(
								/* translators: %s: branch name. */
								__( 'Selected branch %s.', 'ran-booster' ),
								$select
							),
						),
					)
					: array( 'mode' => 'lookup' ) + self::branch_error( 400, 'invalid_branch', __( 'Enter a valid branch name.', 'ran-booster' ) )
			);
			return true;
		}

		$dispatch_request                 = $request;
		$dispatch_request['context']      = $context;
		$dispatch_request['package_type'] = $package_type;
		$operation                        = $do_list ? 'list' : ( $do_lookup ? 'lookup' : 'switch_preflight' );
		$result                           = $this->dispatch_branch_operation( $operation, $dispatch_request, $verified_identifier );
		$recorded                         = array(
			'mode'    => 'switch_preflight' === $operation ? ( $result['success'] ? 'switch_confirm' : 'switch_error' ) : $operation,
			'success' => $result['success'],
			'status'  => $result['status'],
			'data'    => $result['data'],
		);
		if ( 'list' === $operation ) {
			$recorded['filter'] = $filter_query;
		}
		self::record_branch_field_result( $result_key, $recorded );
		return true;
	}

	/**
	 * Classify a branch lookup/list/preflight failure into closed copy and optional authorized credential link.
	 *
	 * @return array{success: false, status: int, data: array<string, mixed>}
	 */
	private function classify_branch_failure( Throwable $failure, string $operation, string $provider_code, string $provider_label, bool $anonymous, string $credential_id = '' ): array {
		if ( $failure instanceof InvalidProviderCode || $failure instanceof UnknownProvider ) {
			return self::branch_error( 400, 'provider_unavailable', __( 'The selected Git provider is not available.', 'ran-booster' ) );
		}
		if ( $failure instanceof UnsupportedProviderCapability ) {
			return self::branch_error(
				501,
				'unsupported_capability',
				'list' === $operation
					? __( 'The selected Git provider does not support listing branches.', 'ran-booster' )
					: __( 'The selected Git provider does not support this branch operation.', 'ran-booster' )
			);
		}
		if ( $failure instanceof InvalidPackageSubdirectory ) {
			return self::branch_error( 400, 'invalid_subdirectory', __( 'Enter a repository-relative subdirectory. Do not use a leading slash, empty path segments, or current-directory and parent-directory segments.', 'ran-booster' ) );
		}
		if ( $failure instanceof InvalidArgumentException ) {
			return self::branch_error( 400, 'invalid_request', __( 'Check the Git provider, repository, credential, and branch fields.', 'ran-booster' ) );
		}
		if ( $failure instanceof RuntimeException ) {
			if ( PackageRepositoryRequestResolver::CODE_REPOSITORY_IDENTITY_MISMATCH === (int) $failure->getCode() ) {
				return self::branch_error( 409, 'repository_changed', __( 'The repository changed identity on the provider. Review the package source before continuing.', 'ran-booster' ) );
			}
			$provider_failure = ProviderFailure::from_throwable( $failure );
			$rate_limit       = $provider_failure?->rate_limit( $provider_label, time() );
			if ( null !== $rate_limit
				|| in_array( $provider_failure?->reason, array( 'rate_limited', 'rate_limited_secondary' ), true )
				|| 429 === (int) $failure->getCode() ) {
				if ( $anonymous && null !== $rate_limit ) {
					AnonymousLookupCooldown::record( $provider_code, $rate_limit );
				}
				$suffix = $anonymous ? __( 'Or choose a dedicated lookup credential in provider settings.', 'ran-booster' ) : '';
				$extra  = array();
				if ( null !== $rate_limit ) {
					$extra['rate_limit'] = $rate_limit;
				}
				if ( '' !== $suffix ) {
					$extra['message_suffix'] = $suffix;
				}
				return self::branch_error(
					429,
					$anonymous ? 'lookup_rate_limited' : 'rate_limited',
					trim( ProviderFailure::rate_limit_message( $rate_limit ) . ' ' . $suffix ),
					$extra
				);
			}
			if ( 'repository_identity_changed' === $provider_failure?->reason ) {
				return self::branch_error( 409, 'repository_changed', __( 'The repository changed identity on the provider. Review the package source before continuing.', 'ran-booster' ) );
			}
			if ( 'ref_not_found' === $provider_failure?->reason ) {
				return self::branch_error( 404, 'branch_not_found', __( 'The selected branch could not be found. Check the branch name on the provider.', 'ran-booster' ) );
			}
			if ( 'credential_expired' === $provider_failure?->reason ) {
				return $this->credential_branch_failure(
					401,
					'credential_expired',
					__( 'The selected credential has expired. Replace or update it.', 'ran-booster' ),
					$provider_code,
					$credential_id
				);
			}
			if ( 'credential_rejected' === $provider_failure?->reason || 401 === (int) $failure->getCode() ) {
				return $this->credential_branch_failure(
					401,
					'credential_rejected',
					__( 'The Git provider rejected the selected credential. Replace or update it.', 'ran-booster' ),
					$provider_code,
					$credential_id
				);
			}
			if ( 'permission_denied' === $provider_failure?->reason || 403 === (int) $failure->getCode() ) {
				return $this->credential_branch_failure(
					403,
					'access_denied',
					__( 'The Git provider denied access. Check credential permissions or repository access.', 'ran-booster' ),
					$provider_code,
					$credential_id
				);
			}
			if ( in_array( $provider_failure?->reason, array( 'repository_not_found', 'repository_not_found_or_no_access' ), true ) || 404 === (int) $failure->getCode() ) {
				return self::branch_error( 404, 'not_found', __( 'The repository could not be found, or the selected credential cannot access it.', 'ran-booster' ) );
			}
			$carried = ProviderFailure::carried( $failure )?->message();
			if ( in_array( $provider_failure?->reason, array( 'credential_missing', 'credential_store_unavailable', 'credential_format_invalid' ), true ) ) {
				return $this->credential_branch_failure(
					502,
					'credential_unavailable',
					$carried ?? __( 'Booster could not read the saved credential.', 'ran-booster' ),
					$provider_code,
					$credential_id
				);
			}
			return self::branch_error( 502, 'provider_unreachable', $carried ?? __( 'The Git provider could not be reached or returned an invalid response. Try again later.', 'ran-booster' ) );
		}

		return self::branch_error( 502, 'provider_unreachable', __( 'The Git provider could not be reached or returned an invalid response. Try again later.', 'ran-booster' ) );
	}

	/**
	 * Build a branch failure payload with a closed server-generated Credentials link only when the user holds authority.
	 *
	 * @return array{success: false, status: int, data: array<string, mixed>}
	 */
	private function credential_branch_failure( int $status, string $reason, string $message, string $provider_code, string $credential_id ): array {
		$credential_link = ProviderTabLinks::credential_link( $this->links, $provider_code, $credential_id );

		return self::branch_error(
			$status,
			$reason,
			$message,
			null !== $credential_link ? array( 'credential_link' => $credential_link ) : array()
		);
	}

	private function branch_list_partial_message( ?string $reason, string $provider_label ): string {
		$provider = '' !== $provider_label ? $provider_label : __( 'the Git provider', 'ran-booster' );
		return match ( $reason ) {
			RepositoryBranchListResult::LIMIT => __( 'Showing the first part of the branch list. Type a branch name directly if the one you want is not shown.', 'ran-booster' ),
			RepositoryBranchListResult::RATE_LIMIT => sprintf(
				/* translators: %s: Git provider label. */
				__( 'Showing a partial branch list because %s reached its rate limit. Type a branch name directly or try again later.', 'ran-booster' ),
				$provider
			),
			RepositoryBranchListResult::AUTHORIZATION => __( 'Showing a partial branch list because access to remaining pages was denied. Type a branch name directly if needed.', 'ran-booster' ),
			RepositoryBranchListResult::PROVIDER => sprintf(
				/* translators: %s: Git provider label. */
				__( 'Showing a partial branch list because %s stopped returning pages. Type a branch name directly or try again later.', 'ran-booster' ),
				$provider
			),
			default => '',
		};
	}

	private function branch_lookup_message( string $branch, string $short_commit, bool $is_default ): string {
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

	private function find_stored_package( string $type, string $identifier ): ?Package {
		try {
			return 'plugin' === $type
				? $this->plugins?->booster_plugin_from_file( $identifier )
				: $this->themes?->booster_theme_from_stylesheet( $identifier );
		} catch ( Throwable ) {
			return null;
		}
	}

	private function resolver(): ?PackageRepositoryRequestResolver {
		if ( null !== $this->repositories ) {
			return $this->repositories;
		}
		if ( null !== $this->providers ) {
			return new PackageRepositoryRequestResolver( $this->providers );
		}

		return null;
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
			&& ( false !== $package->is_private() || $package->get_provider_code() !== $provider_code ) ) {
			return null;
		}
		$provider = $this->providers?->all()[ $provider_code ] ?? null;
		$profile  = $provider instanceof \RAN\RepositoryProvider\RepositoryBrowser
			&& true === $provider->get_public_repository_browse_metadata()?->supports_provider_default_profile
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
		if ( '' === $identifier ) {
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
			'branch_redirected' => array(
				__( 'The repository or branch lookup was redirected.', 'ran-booster' ),
				__( 'If the branch was renamed, update the branch in package settings; if the repository was renamed or moved, confirm the current name on the provider, stop managing the package without deleting it, and connect it again under the new repository name.', 'ran-booster' ),
			),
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
			'credential_unavailable' => null !== $label
				? array(
					/* translators: %s: saved credential name. */
					sprintf( __( 'Booster could not read the saved credential "%s".', 'ran-booster' ), $label ),
					/* translators: %s: the Secure credential storage section in Booster Settings. */
					sprintf( __( 'Check %s, confirm the credential is still saved, then retry.', 'ran-booster' ), DeploymentOutcome::credential_storage_label() ),
				)
				: array( DeploymentOutcome::message_for_code( 'provider_credential_unavailable' ) ),
			'access_denied' => array(
				null !== $label
					/* translators: %s: saved credential name. */
					? sprintf( __( 'The Git provider denied access for the credential "%s".', 'ran-booster' ), $label )
					: __( 'The Git provider denied access.', 'ran-booster' ),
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

	/**
	 * Render the Branch readiness check failure notice as escaped HTML with one inline
	 * capability-gated link for actionable outcomes; plain-text callers stay on
	 * repository_branch_check_sentences().
	 *
	 * @internal
	 * @param array<string, string>|null $provider_restore_args Explicit Booster restore query args, or null to infer.
	 */
	public static function repository_branch_check_notice_html( ?string $outcome, ?string $credential_label = null, bool $uses_credential = true, string $provider_code = '', bool $provider_unavailable = false, ?array $provider_restore_args = null ): ?string {
		$sentences = self::repository_branch_check_sentences( $outcome, $credential_label, $uses_credential );
		if ( null === $sentences ) {
			return null;
		}
		$label = is_string( $credential_label ) && '' !== trim( $credential_label ) ? trim( $credential_label ) : null;
		if ( in_array( $outcome, array( 'credential_rejected', 'credential_expired', 'access_denied' ), true ) ) {
			$link = ! $provider_unavailable && '' !== $provider_code ? ProviderTabLinks::credential_link( null, $provider_code ) : null;
			/* translators: 1: opening link tag to provider Credentials, or empty string; 2: closing link tag, or empty string. */
			$action = 'access_denied' === $outcome ? __( 'Check the %1$scredential permissions%2$s and repository access.', 'ran-booster' ) : __( '%1$sReplace or update it%2$s.', 'ran-booster' );
			return esc_html( $sentences[0] ) . ' ' . WebhookDisplayModel::link_sentence( $action, is_array( $link ) ? $link['url'] : null, true, false );
		}
		if ( 'credential_unavailable' === $outcome ) {
			/* translators: 1: opening link tag to Secure credential storage in Settings, or empty string; 2: closing link tag, or empty string. */
			return null === $label ? DeploymentOutcomeMessage::for_code_html( 'provider_credential_unavailable' ) : esc_html( $sentences[0] ) . ' ' . WebhookDisplayModel::link_sentence( __( 'Check %1$sSecure credential storage in Settings%2$s, confirm the credential is still saved, then retry.', 'ran-booster' ), WebhookDisplayModel::storage_settings_url(), true, false );
		}
		if ( 'provider_unavailable' === $outcome ) {
			$target = PackageStatusProjection::unavailable_provider_restore_target( $provider_code, $provider_restore_args, AdminRoutes::admin_url(), current_user_can( 'manage_options' ) );
			/* translators: 1: opening link tag to restore the Git provider, or empty string; 2: closing link tag, or empty string. */
			return WebhookDisplayModel::link_sentence( __( 'The saved %1$sGit provider%2$s is unavailable, so Booster could not check the repository and branch.', 'ran-booster' ), '' !== $target['url'] ? $target['url'] : null, true, false );
		}

		return esc_html( implode( ' ', $sentences ) );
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
		if ( 'install' === $operation->operation
			&& DeploymentOutcome::CODE_DEPLOYMENT_DESTINATION_EXISTS === $outcome_code
			&& is_string( $notice['message']['message'] ?? null ) ) {
			$connect_link = $this->unmanaged_connect_link_html( $operation );
			if ( null !== $connect_link ) {
				$notice['message']['message'] .= ' ' . $connect_link;
			}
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
	private function coded_refusal( string $action, string $code, \Closure $add_context_message, ?PackageOperation $operation = null ): bool {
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
		if ( 'package_already_exists' === $code ) {
			$base_message = __( 'That plugin or theme is already installed or managed. No package was overwritten.', 'ran-booster' );
			$connect_link = null !== $operation ? $this->unmanaged_connect_link_html( $operation ) : null;
			$message      = null !== $connect_link ? esc_html( $base_message ) . ' ' . $connect_link : $base_message;
		} else {
			$message = DeploymentOutcomeMessage::for_code_html( $code, link_activity: true );
			if ( DeploymentOutcome::CODE_DEPLOYMENT_DESTINATION_EXISTS === $code && null !== $operation ) {
				$connect_link = $this->unmanaged_connect_link_html( $operation );
				if ( null !== $connect_link ) {
					$message .= ' ' . $connect_link;
				}
			}
		}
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

	/**
	 * Build an escaped "Connect <Package Name> instead" link when a direct install hits an unmanaged eligible package (#1781).
	 */
	private function unmanaged_connect_link_html( PackageOperation $operation ): ?string {
		$connect_target = $this->unmanaged_connect_target( $operation );
		if ( null === $connect_target ) {
			return null;
		}
		$link_label = sprintf(
			/* translators: %s: installed plugin or theme name. */
			__( 'Connect %s instead', 'ran-booster' ),
			$connect_target['name']
		);

		return '<a href="' . esc_url( $connect_target['url'] ) . '">' . esc_html( $link_label ) . '</a>';
	}

	/**
	 * Resolve an actionable Connect link when a direct install refusal hits an unmanaged, eligible package at the target slug (#1781).
	 *
	 * @return array{name: string, url: string}|null
	 */
	private function unmanaged_connect_target( PackageOperation $operation ): ?array {
		$slug = $operation->package_slug;
		if ( 'install' !== $operation->operation || null === $slug || '' === $slug ) {
			return null;
		}
		$type = $operation->package_type;
		if ( ! current_user_can( 'manage_options' )
			|| ! current_user_can( 'theme' === $type ? 'install_themes' : 'install_plugins' )
			|| ! current_user_can( 'theme' === $type ? 'update_themes' : 'update_plugins' )
			|| PackageMutationGuard::is_booster_folder( $type, $slug ) ) {
			return null;
		}
		$repository = 'plugin' === $type ? $this->plugins : $this->themes;
		if ( null === $repository ) {
			return null;
		}
		try {
			if ( $repository->has_managed_folder( $slug ) ) {
				return null;
			}
		} catch ( Throwable ) {
			return null;
		}

		$installed = $this->installed_headers_for_slug( $type, $slug );
		if ( null === $installed || ! PackageConnectionEligibility::is_supported_identifier( $type, $installed['identifier'] ) ) {
			return null;
		}
		$connection = $this->connection(
			$type,
			$installed['identifier'],
			array(
				'update_uri'   => $installed['update_uri'],
				'version'      => $installed['version'],
				'working_copy' => false,
			)
		);
		if ( null === $connection ) {
			return null;
		}
		if ( '' !== $connection['repository']
			&& null !== $operation->provider_code
			&& null !== $operation->repository
			&& ( $connection['provider'] !== $operation->provider_code
				|| 0 !== strcasecmp( $connection['repository'], $operation->repository ) ) ) {
			return null;
		}

		$admin_url = is_multisite() ? network_admin_url( 'admin.php' ) : admin_url( 'admin.php' );
		$url       = $admin_url . '?page=ran-booster-' . ( 'theme' === $type ? 'themes' : 'plugins' ) . '-create&connect=' . rawurlencode( $installed['identifier'] );
		if ( null !== $operation->provider_code && '' !== $operation->provider_code ) {
			$url .= '&provider=' . rawurlencode( $operation->provider_code );
		}
		if ( null !== $operation->repository && '' !== $operation->repository ) {
			$url .= '&repository=' . rawurlencode( $operation->repository );
		}
		if ( null !== $operation->subdirectory && '' !== $operation->subdirectory ) {
			$url .= '&subdirectory=' . rawurlencode( $operation->subdirectory );
		}

		return array(
			'name' => $installed['name'],
			'url'  => $url,
		);
	}

	/**
	 * Read unambiguous installed headers at `$slug` for Connect link eligibility.
	 *
	 * @return array{identifier: string, name: string, update_uri: string, version: ?string}|null
	 */
	private function installed_headers_for_slug( string $type, string $slug ): ?array {
		if ( 'plugin' === $type ) {
			if ( ! function_exists( 'get_plugins' ) && ! function_exists( __NAMESPACE__ . '\\get_plugins' ) && defined( 'ABSPATH' ) && is_readable( ABSPATH . 'wp-admin/includes/plugin.php' ) ) {
				include_once ABSPATH . 'wp-admin/includes/plugin.php';
			}
			if ( ! function_exists( 'get_plugins' ) && ! function_exists( __NAMESPACE__ . '\\get_plugins' ) ) {
				return null;
			}
			$matches = array();
			foreach ( get_plugins() as $plugin_file => $headers ) {
				if ( is_string( $plugin_file )
					&& str_contains( $plugin_file, '/' )
					&& is_array( $headers )
					&& PackageDirectory::names_collide( PackageDirectory::installed_slug( 'plugin', $plugin_file ), $slug ) ) {
					$matches[ $plugin_file ] = $headers;
				}
			}
			if ( 1 !== count( $matches ) ) {
				return null;
			}
			$identifier = (string) array_key_first( $matches );
			$headers    = $matches[ $identifier ];

			return array(
				'identifier' => $identifier,
				'name'       => is_string( $headers['Name'] ?? null ) && '' !== trim( $headers['Name'] ) ? trim( $headers['Name'] ) : $slug,
				'update_uri' => is_string( $headers['UpdateURI'] ?? null ) ? $headers['UpdateURI'] : '',
				'version'    => is_string( $headers['Version'] ?? null ) ? $headers['Version'] : null,
			);
		}

		$matches = array();
		if ( function_exists( 'wp_get_themes' ) || function_exists( __NAMESPACE__ . '\\wp_get_themes' ) ) {
			foreach ( wp_get_themes() as $stylesheet => $candidate ) {
				if ( is_string( $stylesheet )
					&& '' !== $stylesheet
					&& PackageDirectory::names_collide( $stylesheet, $slug )
					&& $candidate->exists()
					&& false === $candidate->errors() ) {
					$matches[ $stylesheet ] = $candidate;
				}
			}
			if ( count( $matches ) > 1 ) {
				return null;
			}
		}
		if ( array() === $matches && ( function_exists( 'wp_get_theme' ) || function_exists( __NAMESPACE__ . '\\wp_get_theme' ) ) ) {
			$candidate = wp_get_theme( $slug );
			if ( $candidate->exists() && false === $candidate->errors() ) {
				$matches[ $slug ] = $candidate;
			}
		}
		if ( 1 !== count( $matches ) ) {
			return null;
		}
		$identifier = (string) array_key_first( $matches );
		$theme      = $matches[ $identifier ];
		$raw_name   = $theme->get( 'Name' );
		$raw_uri    = $theme->get( 'UpdateURI' );
		$raw_ver    = $theme->get( 'Version' );

		return array(
			'identifier' => $identifier,
			'name'       => is_string( $raw_name ) && '' !== trim( $raw_name ) ? trim( $raw_name ) : $identifier,
			'update_uri' => is_string( $raw_uri ) ? $raw_uri : '',
			'version'    => is_string( $raw_ver ) ? $raw_ver : null,
		);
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
			'working_copy' => 'plugin' === $operation->package_type
				? __( 'Booster will not delete a version-controlled working copy from disk. Use Stop managing plugin to remove it from Booster management, then remove the folder on disk or from WordPress’s Plugins screen.', 'ran-booster' )
				: __( 'Booster will not delete a version-controlled working copy from disk. Use Stop managing theme to remove it from Booster management, then remove the folder on disk or from WordPress’s Themes screen.', 'ran-booster' ),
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
