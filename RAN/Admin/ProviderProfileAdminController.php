<?php
/**
 * Admin controller for Git provider credential and webhook profile mutations.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Admin;

use RAN\Admin\Component\{AdminNotice, NonceField, NoticeIcon};
use RAN\Admin\Feedback\FeedbackFlash;
use RAN\Admin\Interaction\{AdminHttpTransport, CoreAdminInteractionFacade, SignedAdminInteractionRequest};
use RAN\Admin\WebhookManagement\Display\WebhookDisplayModel;
use RAN\Admin\WebhookManagement\WebhookReadiness;
use RAN\Dashboard;
use RAN\Deployment\{PackageMutationGuard, RepositoryBranchCheckEvidenceStore};
use RAN\Logging\BoosterLogger;
use RAN\PackageConnectionEligibility;
use RAN\RepositoryProvider\{InvalidCredentialInput, InvalidWebhookInput, ProviderCode, ProviderMetadata, ProviderRegistry, WebhookNormalizer, WebhookVerificationSchemePolicy};
use RAN\Secrets\{CredentialAuthority, SecretsFile, SecretsStorageProvisioner, SecretsStorageUnavailable};
use RAN\Settings\PublicRepositoryLookupProfileStore;
use RAN\Storage\CredentialUsageReader;
use RAN\Webhook\WebhookStateStore;
use RAN\WordPress\WordPressUpdaterLock;

/**
 * Thin HTTP, nonce, capability, HTMX, and PRG transport boundary for provider credential and webhook profiles.
 *
 * @internal Core provider-profile request and response owner.
 */
class ProviderProfileAdminController {
	public const TARGET_KEY                    = 'core_provider_profiles';
	public const TARGET_SELECTOR               = '#ran-booster-provider-profile-region';
	public const MODAL_AJAX_ACTION             = 'ran_booster_provider_modal';
	public const ROTATED_SECRET                = 'ran_booster_rotated_secret';
	public const ROTATED_SECRET_NONCE          = 'ran_booster_rotated_secret_nonce';
	public const MANUAL_WEBHOOK_ERROR_REGION   = 'ran-booster-manual-webhook-profile-error';
	private const string PROFILE_ID_PATTERN    = '/\A[A-Za-z0-9_-]{3,64}\z/D';
	private const array NO_STORE_HEADERS       = array(
		'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
		'Pragma'        => 'no-cache',
		'X-Robots-Tag'  => 'noindex, nofollow',
		'Vary'          => 'Cookie',
	);
	private const STORAGE_UNAVAILABLE_TEMPLATE = 'Encrypted credential storage is unavailable. Open %1$sSecure credential storage%2$s to set it up or repair it.';
	private const PROFILE_ERROR_REGIONS        = array(
		'save-access-profile'    => 'ran-booster-access-profile-error',
		'swap-access-profile'    => 'ran-booster-swap-access-profile-error',
		'delete-access-profile'  => 'ran-booster-delete-access-profile-error',
		'save-webhook-profile'   => 'ran-booster-webhook-profile-error',
		'delete-webhook-profile' => 'ran-booster-delete-webhook-profile-error',
	);
	private CredentialProfileService $credential_profiles;
	private WebhookProfileService $webhook_profiles;
	private ?ProviderCode $validation_response_provider = null;
	/** @var array<string, array<string, string>> */
	private static array $pending_field_errors = array();
	/** @var array<string, array{kind: string, id: string}> */
	private static array $pending_confirm = array();
	/**
	 * Pending native (non-HTMX) webhook-secret failure state for the current POST render.
	 * Never stores secret material or nonces.
	 *
	 * @var array<string, array{
	 *     id: string,
	 *     label: string,
	 *     scope: string,
	 *     target: string,
	 *     form_source?: string,
	 *     error: string,
	 *     field_errors: array<string, string>
	 * }>
	 */
	private static array $pending_webhook_failure = array();

	/** @return array<string, string> */
	public static function take_field_errors( string $provider ): array {
		$errors = self::$pending_field_errors[ $provider ] ?? array();
		unset( self::$pending_field_errors[ $provider ] );

		return $errors;
	}

	/**
	 * Sanitize a submitted credential URL for native error-draft echo without stripping percent-escapes,
	 * preserving only URLs accepted by CredentialProfileService::is_valid_credential_url().
	 *
	 * @internal
	 */
	public static function sanitize_draft_url_field( string $value ): string {
		$trimmed = trim( $value, ' ' );

		return CredentialProfileService::is_valid_credential_url( $trimmed ) ? $trimmed : '';
	}

	/** @return array{kind: string, id: string}|null */
	public static function take_pending_confirm( string $provider ): ?array {
		$pending = self::$pending_confirm[ $provider ] ?? null;
		unset( self::$pending_confirm[ $provider ] );

		return $pending;
	}

	/**
	 * Consume the pending native webhook-secret failure state for one provider, if any.
	 *
	 * @return array{
	 *     id: string,
	 *     label: string,
	 *     scope: string,
	 *     target: string,
	 *     form_source?: string,
	 *     error: string,
	 *     field_errors: array<string, string>
	 * }|null
	 */
	public static function take_webhook_failure( string $provider ): ?array {
		$pending = self::$pending_webhook_failure[ $provider ] ?? null;
		unset( self::$pending_webhook_failure[ $provider ] );

		return $pending;
	}

	public function __construct(
		private Dashboard $dashboard,
		private ProviderRegistry $providers,
		private SecretsFile $secrets,
		ManagedPackageWebhookAuthorityResolver $webhook_authorities,
		WordPressUpdaterLock $updater_lock,
		CredentialUsageReader $credential_usage,
		PublicRepositoryLookupProfileStore $public_lookup_profiles,
		private CredentialExpiryObservationStore $expiry_observations,
		private ?CoreAdminInteractionFacade $interaction = null,
		?RepositoryBranchCheckEvidenceStore $branch_check_evidence = null,
		?\RAN\Activity\ActivityStore $activity = null,
		?SecretsStorageProvisioner $secrets_storage = null,
		?WebhookStateStore $webhook_state = null
	) {
		$this->expiry_observations->read_material_tags_with( $this->secrets->credential_material_tag( ... ) );
		$this->credential_profiles = new CredentialProfileService(
			$this->providers,
			$this->secrets,
			$updater_lock,
			$credential_usage,
			$public_lookup_profiles,
			$this->expiry_observations,
			$branch_check_evidence ?? new RepositoryBranchCheckEvidenceStore(),
			$secrets_storage,
			$activity
		);
		$this->webhook_profiles    = new WebhookProfileService( $this->providers, $this->secrets, $webhook_authorities, $secrets_storage, $webhook_state );
	}

	/**
	 * Build the target-bound WordPress nonce action for a credential or webhook mutation/validation.
	 *
	 * Binds every operation to its action kind, provider code, and (when targeting an existing
	 * profile) profile ID so a nonce minted for one operation, provider, or profile cannot be
	 * replayed against another.
	 */
	public static function nonce_action( string $action, string $provider, ?string $profile_id = null ): string {
		$normalized_id = is_string( $profile_id ) ? trim( $profile_id ) : '';
		$operation     = match ( $action ) {
			'save-access-profile'     => '' === $normalized_id ? 'create-access-profile' : 'replace-access-profile',
			'swap-access-profile'     => 'swap-access-profile',
			'delete-access-profile'   => 'delete-access-profile',
			'validate-access-profile' => 'validate-access-profile',
			'save-webhook-profile'    => '' === $normalized_id ? 'create-webhook-profile' : 'replace-webhook-profile',
			'delete-webhook-profile'  => 'delete-webhook-profile',
			default                   => 'invalid-operation',
		};
		if ( 'invalid-operation' === $operation
			|| 1 !== preg_match( '/\A[a-z][a-z0-9-]{0,31}\z/D', $provider )
			|| ( '' !== $normalized_id && 1 !== preg_match( self::PROFILE_ID_PATTERN, $normalized_id ) ) ) {
			return 'ran-booster-credential|invalid|' . hash( 'sha256', implode( "\0", array( $action, $provider, $normalized_id ) ) );
		}
		$parts = array( 'ran-booster-credential', $operation, $provider );
		if ( '' !== $normalized_id ) {
			$parts[] = $normalized_id;
		}

		return implode( '|', $parts );
	}

	/** Build the provider-bound WordPress nonce action for saving a provider's default public lookup profile. */
	public static function public_lookup_nonce_action( string $provider ): string {
		return 1 === preg_match( '/\A[a-z][a-z0-9-]{0,31}\z/D', $provider )
			? 'ran-booster-save-public-lookup-profile|' . $provider
			: 'ran-booster-save-public-lookup-profile|invalid|' . hash( 'sha256', $provider );
	}

	/** Build the provider-bound WordPress nonce action for fetching on-demand provider modal HTML fragments. */
	public static function modal_nonce_action( string $provider ): string {
		return 1 === preg_match( '/\A[a-z][a-z0-9-]{0,31}\z/D', $provider )
			? 'ran-booster-provider-modal|' . $provider
			: 'ran-booster-provider-modal|invalid|' . hash( 'sha256', $provider );
	}

	/**
	 * Serve an on-demand same-origin HTMX provider modal fragment with fresh target-bound nonces and no-store headers.
	 */
	public function handle_modal_fragment(): never {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Nonce is verified inside modal_fragment_response() before rendering.
		$response = $this->modal_fragment_response( $_GET );
		AdminHttpTransport::send_htmx_ajax_html( $response['status'], $response['html'], $response['headers'] );
	}

	/**
	 * Validate capability, credential authority, provider-bound nonce, and allowlisted modal parameters, then render one modal fragment.
	 *
	 * @param array<array-key, mixed> $query Untrusted GET parameters.
	 * @return array{status: int, html: string, headers: array<string, string>}
	 */
	public function modal_fragment_response( array $query, ?string $method = null, ?bool $is_htmx = null ): array {
		$empty           = static fn ( int $status ): array => array(
			'status'  => $status,
			'html'    => '',
			'headers' => self::NO_STORE_HEADERS,
		);
		$resolved_method = strtoupper( trim( $method ?? ( is_string( $_SERVER['REQUEST_METHOD'] ?? null ) ? $_SERVER['REQUEST_METHOD'] : '' ) ) );
		if ( 'GET' !== $resolved_method ) {
			return $empty( 405 );
		}
		if ( ! ( $is_htmx ?? AdminHttpTransport::is_htmx_request() ) ) {
			return $empty( 400 );
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			return $empty( 403 );
		}
		try {
			$provider = $this->provider_code( $query );
		} catch ( CredentialRequestException ) {
			return $empty( 404 );
		}
		$raw_nonce = is_string( $query['_wpnonce'] ?? null ) ? trim( wp_unslash( $query['_wpnonce'] ) ) : '';
		if ( ! AdminHttpTransport::verify_nonce( $raw_nonce, self::modal_nonce_action( $provider->value ) ) ) {
			return $empty( 403 );
		}
		$modal = is_string( $query['modal'] ?? null ) ? sanitize_key( wp_unslash( $query['modal'] ) ) : '';
		if ( 'manual-setup' === $modal ) {
			$repository_id = AdminRoutes::repository_id( is_string( $query['repository_id'] ?? null ) ? wp_unslash( $query['repository_id'] ) : null );
			if ( '' === $repository_id ) {
				return $empty( 400 );
			}
			$html = $this->render_manual_setup_fragment( $provider, $repository_id );
			if ( null === $html || '' === trim( $html ) ) {
				return $empty( 404 );
			}

			return array(
				'status'  => 200,
				'html'    => $html,
				'headers' => self::NO_STORE_HEADERS,
			);
		}
		if ( ! CredentialAuthority::held() ) {
			return $empty( 403 );
		}
		if ( ! in_array( $modal, array( 'access', 'webhook', 'delete-access', 'swap-access' ), true ) ) {
			return $empty( 400 );
		}
		$raw_id = is_string( $query['id'] ?? null ) ? trim( wp_unslash( $query['id'] ) ) : '';
		if ( '' !== $raw_id && 1 !== preg_match( self::PROFILE_ID_PATTERN, $raw_id ) ) {
			return $empty( 400 );
		}
		if ( '' === $raw_id && in_array( $modal, array( 'delete-access', 'swap-access' ), true ) ) {
			return $empty( 400 );
		}
		$context             = is_string( $query['context'] ?? null ) && 'repository' === sanitize_key( wp_unslash( $query['context'] ) ) ? 'repository' : '';
		$raw_return_url      = is_string( $query['return_url'] ?? null ) ? trim( wp_unslash( $query['return_url'] ) ) : '';
		$return_url_fragment = strpos( $raw_return_url, '#' );
		$return_url_base     = false === $return_url_fragment ? $raw_return_url : substr( $raw_return_url, 0, $return_url_fragment );
		$return_url          = '' !== $return_url_base
			&& 1 !== preg_match( '/[\x00-\x1F\x7F]/', $return_url_base )
			&& str_starts_with( $return_url_base, '/' )
			&& ! str_starts_with( $return_url_base, '//' )
			&& ! str_starts_with( $return_url_base, '/\\' )
			? esc_url_raw( $return_url_base )
			: '';
		$html                = $this->dashboard->render_provider_modal_fragment( $provider->value, $modal, $raw_id, $return_url, $context );
		if ( null === $html || '' === trim( $html ) ) {
			return $empty( 404 );
		}

		return array(
			'status'  => 200,
			'html'    => $html,
			'headers' => self::NO_STORE_HEADERS,
		);
	}

	/** @param array<string, mixed> $request Untrusted request fields. */
	private static function request_nonce_action( string $action, #[\SensitiveParameter] array $request ): string {
		$provider = self::request_string( $request, 'provider' );
		if ( ! array_key_exists( 'id', $request ) ) {
			$profile_id = null;
		} elseif ( is_string( $request['id'] ) ) {
			$trimmed    = trim( wp_unslash( $request['id'] ) );
			$profile_id = '' === $trimmed ? null : $trimmed;
		} else {
			return 'ran-booster-credential|invalid|non-string-id';
		}

		return self::nonce_action( $action, $provider, $profile_id );
	}

	/**
	 * Handle create, replace, swap, and delete requests for repository credentials and webhook secrets.
	 *
	 * @param array<string, mixed> $request Untrusted request fields, validated before use.
	 */
	public function manage_credential_profiles( #[\SensitiveParameter] array $request ): void {
		$action       = is_string( $request['action'] ?? null ) ? $request['action'] : '';
		$error_region = $this->profile_error_region( $action, $request );
		$this->authorize( self::request_nonce_action( $action, $request ), $error_region );
		$interaction_request = null;
		$rotated_webhook     = null;
		$saved_credential_id = null;
		$return_url          = null;
		$message             = '';
		$warning             = false;
		$provider            = null;
		$id                  = null;
		$validation_errors   = array();
		try {
			$provider = $this->provider_code( $request );
			if ( null !== $this->interaction ) {
				$interaction_request = $this->interaction->provider_profile_request( $action, $provider->value, array(), $error_region );
			}
			$this->assert_file_mods_allowed( $action );
			$id        = $this->profile_id( $request );
			$confirmed = '1' === ( $request['confirmed'] ?? null );
			if ( AdminHttpTransport::is_htmx_request() && null !== $error_region && in_array( $action, array( 'save-access-profile', 'save-webhook-profile' ), true ) ) {
				$validation_errors = $this->collect_profile_validation_errors( $action, $provider, $id, $request );
			}
			if ( array() !== $validation_errors ) {
				$message = '';
			} elseif ( 'swap-access-profile' === $action ) {
				if ( ! $confirmed ) {
					$this->require_confirmation( $provider, 'swap-credential', $this->credential_profiles->assert_swappable( $provider, $id ), __( 'Confirm this credential swap before continuing.', 'ran-booster' ) );
					return;
				}
				$message = $this->credential_profiles->swap( $provider, $id, $this->replacement_profile_id( $request ), '1' === ( $request['transfer_public_lookup'] ?? null ) );
			} elseif ( 'delete-access-profile' === $action ) {
				if ( ! $confirmed ) {
					$this->require_confirmation( $provider, 'delete-credential', $this->credential_profiles->assert_removable( $provider, $id ), __( 'Confirm this deletion before continuing.', 'ran-booster' ) );
					return;
				}
				$deleted = $this->credential_profiles->delete( $provider, $id, $this->replacement_profile_id( $request ), '1' === ( $request['transfer_public_lookup'] ?? null ) );
				$message = $deleted['message'];
				$warning = $deleted['warning'];
			} elseif ( 'delete-webhook-profile' === $action ) {
				if ( ! $confirmed ) {
					$this->require_confirmation( $provider, 'delete-webhook-secret', $this->webhook_profiles->assert_removable( $provider, $id ), __( 'Confirm this deletion before continuing.', 'ran-booster' ) );
					return;
				}
				$message = $this->webhook_profiles->delete( $provider, $id );
			} else {
				$label = sanitize_text_field( self::request_string( $request, 'label' ) );
				if ( '' === trim( $label ) ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed translated failure text is escaped by the controller response boundary, not when thrown.
					throw new CredentialRequestException( __( 'Enter a label for this credential.', 'ran-booster' ), field: 'label' );
				}
				if ( 'save-access-profile' === $action ) {
					$manual_expiry_submitted = array_key_exists( 'expires_on', $request );
					$raw_expires_on          = $manual_expiry_submitted && is_string( $request['expires_on'] )
						? wp_unslash( $request['expires_on'] )
						: ( $request['expires_on'] ?? null );
					$saved                   = $this->credential_profiles->save(
						$provider,
						$id,
						$label,
						sanitize_key( self::request_string( $request, 'kind' ) ),
						is_array( $request['configuration'] ?? null ) ? wp_unslash( $request['configuration'] ) : array(),
						trim( self::request_string( $request, 'secret' ) ),
						$manual_expiry_submitted,
						$raw_expires_on,
						isset( $request['self_destruct'] ) && '1' === $request['self_destruct']
					);
					$saved_credential_id     = $saved['id'];
					$message                 = $saved['message'];
					$warning                 = $saved['warning'];
				} else {
					$saved           = $this->webhook_profiles->save(
						$provider,
						$id,
						$label,
						sanitize_key( self::request_string( $request, 'scope' ) ),
						sanitize_text_field( self::request_string( $request, 'target' ) ),
						trim( self::request_string( $request, 'secret' ) )
					);
					$rotated_webhook = $saved['rotated_webhook'];
					$message         = $saved['message'];
				}
			}
			if ( array() === $validation_errors ) {
				$message = $this->bounded_interaction_error( $message, false );
			}
			if ( 'save-access-profile' === $action && null !== $saved_credential_id ) {
				$return_url = $this->install_return_url( $request, $provider, $saved_credential_id );
			}
			if ( null === $return_url && null !== $rotated_webhook && null !== $this->interaction ) {
				// The success page names the repositories this secret's new value affects.
				$interaction_request = $this->interaction->provider_profile_request( $action, $provider->value, self::rotation_args( $provider->value, $rotated_webhook ), $error_region );
			}
		} catch ( \Throwable $exception ) {
			$this->profile_failure( $action, $interaction_request, $exception, $provider, $id, $request );
			return;
		}
		if ( array() !== $validation_errors && null !== $error_region ) {
			\RAN\Activity\ActivityStore::announce_held();
			$this->respond_to_htmx_validation_errors( $action, $provider, $error_region, $validation_errors, $request );
		}
		if ( null !== $return_url ) {
			$this->complete_install_return( $return_url, $message );
		}
		$this->complete_mutation( $message, $interaction_request, $warning );
	}

	/**
	 * Validate a saved repository credential against its Git provider and report bounded feedback.
	 *
	 * @param array<string, mixed> $request Untrusted request fields, validated before use.
	 */
	public function manage_credential_validation( array $request, bool $htmx_request ): void {
		$validation_id = $this->validation_error_credential_id( $request );
		$this->authorize(
			self::request_nonce_action( 'validate-access-profile', $request ),
			null !== $validation_id ? 'ran-booster-credential-validation-error-' . $validation_id : null,
			null !== $validation_id
				? fn ( string $message ): never => $this->respond_to_htmx_credential_validation_expired( $validation_id, $message )
				: null
		);
		$provider = null;
		$id       = null;
		$message  = null;
		$error    = null;
		$status   = 200;
		try {
			$provider = $this->provider_code( $request );
			$id       = $this->profile_id( $request );
			if ( null === $id ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed translated failure text is escaped by the controller response boundary, not when thrown.
				throw new CredentialRequestException( __( 'Choose a repository credential to validate.', 'ran-booster' ) );
			}
			$result = $this->credential_profiles->check_credential( $provider, $id );
			if ( null === $result ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed translated failure text is escaped by the controller response boundary, not when thrown.
				throw new CredentialRequestException( __( 'Credential validation is unavailable for this Git provider.', 'ran-booster' ) );
			}
			if ( $result->is_valid() ) {
				$message = __( 'Repository credential validated successfully.', 'ran-booster' );
			} else {
				$error = $result->get_display_message();
				if ( null === $error ) {
					throw new \LogicException( 'Invalid credential validation results require a core display message.' );
				}
				if ( $htmx_request ) {
					$status = 422;
				}
			}
		} catch ( \Throwable $exception ) {
			$status = $exception instanceof CredentialRequestException ? 422 : 500;
			if ( ! $htmx_request && $provider instanceof ProviderCode && is_string( $id ) ) {
				$error = $this->input_error( $exception ) ?? __( 'Booster could not complete the credential request.', 'ran-booster' );
				BoosterLogger::log_exception(
					'credential validation failed',
					$exception,
					array(
						'diagnostic_id' => 'ran_booster_credentials_error',
						'event'         => 'credential_validation_failed',
						'operation'     => 'validate-access-profile',
						'source'        => 'admin',
						'step'          => 'credential_validation',
					)
				);
			} else {
				$error = $this->record_failure( $exception, 'validate-access-profile', 'credential_validation', $this->input_error( $exception ), 'credential_validation_error' );
			}
		}
		if ( ! $htmx_request && null !== $message && null === $error && $provider instanceof ProviderCode ) {
			\RAN\Activity\ActivityStore::announce_held();
			FeedbackFlash::enqueue( 'credential_validated' );
			$this->redirect_native_success( $this->provider_return_url( $provider, 'credentials' ) );
			return;
		}
		if ( ! $htmx_request && $provider instanceof ProviderCode && is_string( $id ) ) {
			$this->dashboard->set_credential_validation_feedback( $provider->value, $id, $message, $error );
		}
		$this->validation_response_provider = $provider;
		if ( $htmx_request ) {
			// The response ends the request, so the saved expiry observation's ran_booster_activity_recorded listeners run first.
			\RAN\Activity\ActivityStore::announce_held();
			if ( $provider instanceof ProviderCode && is_string( $id ) ) {
				$this->respond_to_htmx_credential_validation( $id, $message, $error, $status );
			}
			if ( null === $id ) {
				try {
					$id = $this->profile_id( $request );
				} catch ( CredentialRequestException ) {
					$id = null;
				}
			}
			$this->respond_to_htmx_error(
				$status >= 400 ? $status : 422,
				$error ?? __( 'Booster could not complete the credential request.', 'ran-booster' ),
				is_string( $id ) && '' !== $id ? 'ran-booster-credential-validation-error-' . $id : null,
				feedback_key: 'credential_validation_error'
			);
		}
	}

	/**
	 * Save a provider's default public repository lookup credential (or anonymous access).
	 *
	 * @param array<string, mixed> $request Untrusted request fields, validated before use.
	 */
	public function manage_public_lookup_profile( array $request, bool $htmx_request ): void {
		$this->authorize(
			self::public_lookup_nonce_action( self::request_string( $request, 'provider' ) ),
			'ran-booster-public-lookup-profile-error',
			fn ( string $message ): never => $this->respond_to_htmx_error( 422, $message, 'ran-booster-public-lookup-profile-error', feedback_key: 'public_lookup_profile_error' )
		);
		$provider       = null;
		$raw_profile_id = null;
		$message        = null;
		$error          = null;
		$status         = 200;
		try {
			$provider       = $this->provider_code( $request );
			$raw_profile_id = array_key_exists( 'profile_id', $request )
				? ( is_string( $request['profile_id'] ) ? wp_unslash( $request['profile_id'] ) : $request['profile_id'] )
				: null;
			$message        = $this->credential_profiles->save_public_lookup_profile( $provider, $raw_profile_id );
		} catch ( \Throwable $exception ) {
			$error  = $this->record_failure( $exception, 'save-public-lookup-profile', 'public_lookup_profile', $this->input_error( $exception ), 'public_lookup_profile_error' );
			$status = $exception instanceof CredentialRequestException ? 422 : 500;
		}
		if ( ! $htmx_request && null !== $message && null === $error && $provider instanceof ProviderCode ) {
			$is_anonymous = ! is_string( $raw_profile_id ) || '' === trim( $raw_profile_id );
			FeedbackFlash::enqueue( $is_anonymous ? 'public_lookup_profile_anonymous' : 'public_lookup_profile_saved' );
			$this->redirect_native_success( $this->provider_return_url( $provider, 'overview' ) );
			return;
		}
		if ( $htmx_request ) {
			if ( $provider instanceof ProviderCode ) {
				$this->respond_to_htmx_public_lookup_profile( $provider->value, $message, $error, $status );
			}
			$this->respond_to_htmx_error(
				$status >= 400 ? $status : 422,
				$error ?? __( 'Booster could not complete the credential request.', 'ran-booster' ),
				'ran-booster-public-lookup-profile-error',
				feedback_key: 'public_lookup_profile_error'
			);
		}
	}

	/**
	 * Signed query arguments that let the success page name a secret whose value just changed.
	 *
	 * @return array{ran_booster_rotated_secret: string, ran_booster_rotated_secret_nonce: string}
	 */
	public static function rotation_args( string $provider, string $id, ?string $nonce = null ): array {
		return array(
			self::ROTATED_SECRET       => $id,
			self::ROTATED_SECRET_NONCE => $nonce ?? wp_create_nonce( 'ran-booster-rotated-secret|' . $provider . '|' . $id ),
		);
	}

	/**
	 * Rotation arguments that are valid for this user and provider, or none.
	 *
	 * @param array<array-key, mixed> $query Untrusted query arguments.
	 * @return array<string, string>
	 */
	public static function verified_rotation( string $provider, array $query ): array {
		$id    = $query[ self::ROTATED_SECRET ] ?? null;
		$nonce = $query[ self::ROTATED_SECRET_NONCE ] ?? null;

		return is_string( $id ) && is_string( $nonce ) && 1 === preg_match( self::PROFILE_ID_PATTERN, $id )
			&& false !== wp_verify_nonce( $nonce, 'ran-booster-rotated-secret|' . $provider . '|' . $id )
				? self::rotation_args( $provider, $id, $nonce )
				: array();
	}

	private function assert_file_mods_allowed( string $action ): void {
		if ( ! PackageMutationGuard::file_mods_disabled() ) {
			return;
		}
		BoosterLogger::log(
			'Credential change refused.',
			array(
				'operation'    => 'credential_profile',
				'outcome_code' => 'file_mods_disallowed',
			)
		);
		if ( in_array( $action, array( 'save-access-profile', 'save-webhook-profile' ), true ) && null === $this->secrets->path() ) {
			$message = WebhookDisplayModel::link_sentence( self::file_mods_storage_sentence(), null, false );
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed translated failure text is escaped by the controller response boundary, not when thrown.
			throw new CredentialRequestException( $message );
		}
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed translated failure text is escaped by the controller response boundary, not when thrown.
		throw new CredentialRequestException( __( 'This site does not allow file changes, so Booster cannot change saved credentials.', 'ran-booster' ) );
	}

	private function require_confirmation( ProviderCode $provider, string $kind, string $validated_id, string $htmx_message ): void {
		if ( AdminHttpTransport::is_htmx_request() ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed translated failure text is escaped by the controller response boundary, not when thrown.
			throw new CredentialRequestException( $htmx_message );
		}
		self::$pending_confirm[ $provider->value ] = array(
			'kind' => $kind,
			'id'   => $validated_id,
		);
	}

	/**
	 * Using, validating or changing a credential needs POST, secret authority, and a matching nonce.
	 *
	 * @param string                         $nonce           Expected nonce action.
	 * @param string|null                    $error_region_id Explicit error-region element id to retarget on HTMX expiry.
	 * @param (callable(string): never)|null $on_expired      Optional custom HTMX expired-session responder.
	 */
	private function authorize( string $nonce, ?string $error_region_id = null, ?callable $on_expired = null ): void {
		if ( ! AdminHttpTransport::is_post_request() ) {
			wp_die( esc_html__( 'Invalid request method.', 'ran-booster' ), '', array( 'response' => 405 ) );
		}
		if ( ! CredentialAuthority::held() ) {
			$message = str_starts_with( $nonce, 'ran-booster-save-public-lookup-profile|' )
				? esc_html__( 'You do not have sufficient permissions to manage Booster Git provider settings.', 'ran-booster' )
				: esc_html__( 'You do not have sufficient permissions to manage Booster credentials.', 'ran-booster' );
			wp_die( $message ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Both closed branches are escaped immediately above.
		}
		\RAN\Admin\Component\NonceField::assert_htmx_nonce(
			$nonce,
			'_wpnonce',
			$error_region_id,
			$on_expired ?? fn ( string $message ): never => $this->respond_to_htmx_error( 422, $message, $error_region_id, feedback_key: 'interaction_validation_failure' )
		);
		check_admin_referer( $nonce );
	}

	/** @param array<string, mixed> $request Untrusted request fields. */
	private static function request_string( #[\SensitiveParameter] array $request, string $key ): string {
		return is_string( $request[ $key ] ?? null ) ? wp_unslash( $request[ $key ] ) : '';
	}

	/** @param array<string, mixed> $request Untrusted request fields. */
	private function validation_error_credential_id( #[\SensitiveParameter] array $request ): ?string {
		$target = $_SERVER['HTTP_HX_TARGET'] ?? null;
		if ( is_string( $target ) && 1 === preg_match( '/\Aran-booster-credential-validation-error-([A-Za-z0-9_-]{3,64})\z/D', trim( $target ), $matches ) ) {
			return $matches[1];
		}
		$trimmed = trim( self::request_string( $request, 'id' ) );

		return 1 === preg_match( self::PROFILE_ID_PATTERN, $trimmed ) ? $trimmed : null;
	}

	/** @param array<string, mixed> $request Untrusted request fields, validated before use. */
	private function profile_id( #[\SensitiveParameter] array $request ): ?string {
		return $this->validated_profile_id( $request, 'id', __( 'Choose a valid credential profile.', 'ran-booster' ) );
	}

	/** @param array<string, mixed> $request Untrusted request fields, validated before use. */
	private function replacement_profile_id( #[\SensitiveParameter] array $request ): ?string {
		return $this->validated_profile_id( $request, 'replacement_id', __( 'Choose a valid replacement.', 'ran-booster' ), 'replacement_id', true );
	}

	/** @param array<string, mixed> $request Untrusted request fields, validated before use. */
	private function validated_profile_id( #[\SensitiveParameter] array $request, string $key, string $error, ?string $field = null, bool $allow_default = false ): ?string {
		if ( ! array_key_exists( $key, $request ) ) {
			return null;
		}
		if ( ! is_string( $request[ $key ] ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed translated failure text is escaped by the controller response boundary, not when thrown.
			throw new CredentialRequestException( $error, field: $field );
		}
		$value = trim( wp_unslash( $request[ $key ] ) );
		if ( '' === $value ) {
			return null;
		}
		if ( ( $allow_default && CredentialProfileService::DEFAULT_PUBLIC_REPLACEMENT === $value ) || 1 === preg_match( self::PROFILE_ID_PATTERN, $value ) ) {
			return $value;
		}
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed translated failure text is escaped by the controller response boundary, not when thrown.
		throw new CredentialRequestException( $error, field: $field );
	}

	/**
	 * Build an allowlisted return URL back to Install Plugin or Install Theme after saving a credential (#891).
	 *
	 * @param array<string, mixed> $request
	 */
	private function install_return_url( #[\SensitiveParameter] array $request, ProviderCode $provider, string $saved_credential_id ): ?string {
		$return_page = sanitize_key( self::request_string( $request, 'return_page' ) );
		if ( ! in_array( $return_page, array( 'ran-booster-plugins-create', 'ran-booster-themes-create' ), true )
			|| 1 !== preg_match( self::PROFILE_ID_PATTERN, $saved_credential_id ) ) {
			return null;
		}
		$is_replace = '' !== trim( self::request_string( $request, 'id' ) );
		$args       = array(
			'page'         => $return_page,
			'provider'     => $provider->value,
			'retry_lookup' => '1',
		);
		if ( $is_replace ) {
			// Replacing a credential (including the site Lookup credential) keeps the form's original Repository access choice.
			$args['return_mode'] = 'replace';
		} else {
			$args['credential_saved'] = $saved_credential_id;
		}
		$return_repository = trim( self::request_string( $request, 'return_repository' ) );
		if ( '' !== $return_repository && PackageConnectionEligibility::is_supported_repository( $return_repository ) ) {
			$args['return_repository'] = $return_repository;
		}
		$return_target_type = 'ran-booster-themes-create' === $return_page ? 'theme' : 'plugin';
		$return_relink      = self::request_string( $request, 'return_relink' );
		$return_connect     = self::request_string( $request, 'return_connect' );
		if ( '' !== $return_relink && PackageConnectionEligibility::is_supported_identifier( $return_target_type, $return_relink ) ) {
			$args['relink'] = $return_relink;
		} elseif ( '' !== $return_connect && PackageConnectionEligibility::is_supported_identifier( $return_target_type, $return_connect ) ) {
			$args['connect'] = $return_connect;
			if ( isset( $args['return_repository'] ) ) {
				$args['repository'] = $args['return_repository'];
			}
		}
		$admin_base = is_multisite() ? network_admin_url( 'admin.php' ) : admin_url( 'admin.php' );

		return add_query_arg( array_map( 'rawurlencode', $args ), $admin_base );
	}

	protected function complete_install_return( string $return_url, string $message ): never {
		// The response ends the request inside the dispatcher's hold, so held Activity listeners run first.
		\RAN\Activity\ActivityStore::announce_held();
		if ( AdminHttpTransport::is_htmx_request() ) {
			$this->emit_htmx_status( 200 );
			AdminHttpTransport::emit_success_trigger( $message );
			$this->emit_htmx_header( 'HX-Redirect', $return_url );
			$this->terminate_htmx_response();
		}
		wp_safe_redirect( $return_url );
		$this->terminate_htmx_response();
	}

	private function complete_mutation( string $message, ?SignedAdminInteractionRequest $request, bool $warning = false ): void {
		if ( null === $request || null === $this->interaction ) {
			$this->dashboard->add_message(
				$warning
					? array(
						'type'    => 'warning',
						'message' => $message,
					)
					: $message
			);
			return;
		}
		// The signed interaction response ends the request inside the dispatcher's hold, so held Activity listeners run first.
		\RAN\Activity\ActivityStore::announce_held();
		if ( $warning ) {
			$this->interaction->respond_to_provider_profile_warning( $request, $message );
		}
		$this->interaction->respond_to_provider_profile_success( $request, $message );
	}

	/** @param array<string, mixed> $submitted_request Untrusted request fields, sanitized before capture. */
	private function profile_failure( string $action, ?SignedAdminInteractionRequest $request, \Throwable $exception, ?ProviderCode $provider = null, ?string $id = null, #[\SensitiveParameter] array $submitted_request = array() ): void {
		$storage_unavailable = $exception instanceof SecretsStorageUnavailable;
		$actionable_error    = $storage_unavailable ? $this->storage_unavailable_error() : $this->input_error( $exception );
		// Take the refusal before the failure notice consumes it, so a signed response can carry it too (#1336).
		$lock_holder = WordPressUpdaterLock::take_refusal();
		$error       = $this->record_failure( $exception, $action, 'credential_profile', $actionable_error );
		$this->dashboard->name_refusing_lock_owner( $lock_holder );
		$htmx_request = AdminHttpTransport::is_htmx_request();
		$error_field  = $this->failure_field( $exception, $action );
		// Render the authorized native credential failure in this POST so its
		// allowlisted draft never needs a redirect, URL payload or persisted store.
		if ( 'save-access-profile' === $action && ! $htmx_request ) {
			if ( $provider instanceof ProviderCode && null !== $error_field ) {
				self::$pending_field_errors[ $provider->value ] = array( $error_field => $error );
			}
			return;
		}
		if ( 'save-webhook-profile' === $action && ! $htmx_request && $provider instanceof ProviderCode && null !== $error_field ) {
			self::$pending_webhook_failure[ $provider->value ] = array(
				'id'           => $id ?? '',
				'label'        => sanitize_text_field( self::request_string( $submitted_request, 'label' ) ),
				'scope'        => sanitize_key( self::request_string( $submitted_request, 'scope' ) ),
				'target'       => sanitize_text_field( self::request_string( $submitted_request, 'target' ) ),
				'form_source'  => 'manual_setup' === ( $submitted_request['form_source'] ?? null ) ? 'manual_setup' : 'webhook_editor',
				'error'        => $error,
				'field_errors' => array( $error_field => $error ),
			);
			return;
		}
		if ( ! $htmx_request && $provider instanceof ProviderCode && is_string( $id ) && '' !== $id && $exception instanceof CredentialRequestException ) {
			$confirm_kind = match ( true ) {
				'delete-access-profile' === $action && 'replacement_id' === $exception->field => 'delete-credential',
				'swap-access-profile' === $action && in_array( $exception->field, array( 'replacement_id', 'transfer_public_lookup' ), true ) => 'swap-credential',
				default => null,
			};
			if ( null !== $confirm_kind && null !== $exception->field ) {
				self::$pending_confirm[ $provider->value ]      = array(
					'kind' => $confirm_kind,
					'id'   => $id,
				);
				self::$pending_field_errors[ $provider->value ] = array( $exception->field => $error );
				return;
			}
		}
		if ( $htmx_request && null !== $actionable_error && null !== $error_field && $provider instanceof ProviderCode ) {
			$error_region = $this->profile_error_region( $action, $submitted_request );
			if ( null !== $error_region ) {
				\RAN\Activity\ActivityStore::announce_held();
				$this->respond_to_htmx_validation_errors(
					$action,
					$provider,
					$error_region,
					array( $error_field => $this->bounded_interaction_error( $error, $storage_unavailable ) ),
					$submitted_request
				);
			}
		}
		if ( null === $request || null === $this->interaction ) {
			if ( $htmx_request ) {
				\RAN\Activity\ActivityStore::announce_held();
				$this->respond_to_htmx_error(
					null !== $actionable_error ? 422 : 500,
					$error,
					$this->profile_error_region( $action, $submitted_request ),
					$error_field,
					null !== $actionable_error ? 'interaction_validation_failure' : 'interaction_unexpected_failure'
				);
			}
			return;
		}
		\RAN\Activity\ActivityStore::announce_held();
		if ( null !== $actionable_error ) {
			$this->interaction->respond_to_provider_profile_validation_failure( $request, $this->bounded_interaction_error( $error, $storage_unavailable ), $error_field );
		}
		$this->interaction->respond_to_provider_profile_unexpected_failure( $request, $lock_holder );
	}

	/**
	 * Translated storage-unavailable error sentence with link placeholders for Secure credential storage.
	 */
	public static function storage_unavailable_sentence(): string {
		/* translators: 1: opening link tag to Secure credential storage; 2: closing link tag. Keep under 255 UTF-8 bytes without tags. */
		return __( 'Encrypted credential storage is unavailable. Open %1$sSecure credential storage%2$s to set it up or repair it.', 'ran-booster' );
	}

	/**
	 * Translated file-mods-disabled storage-setup error sentence with link placeholders for Secure credential storage.
	 */
	public static function file_mods_storage_sentence(): string {
		/* translators: 1: opening link tag to Secure credential storage; 2: closing link tag. Keep under 255 UTF-8 bytes without tags. */
		return __( 'Nothing was saved. This site does not allow file changes, so Booster cannot set up encrypted storage. Open %1$sSecure credential storage%2$s for manual setup instructions.', 'ran-booster' );
	}

	/**
	 * Render a provider-profile error message as escaped HTML, linking Core's fixed
	 * storage-recovery error sentences when the current user can manage options.
	 */
	public static function storage_error_html( string $message ): string {
		$storage_url = WebhookDisplayModel::storage_settings_url();
		$sentences   = array_merge(
			array( self::storage_unavailable_sentence(), self::file_mods_storage_sentence(), self::STORAGE_UNAVAILABLE_TEMPLATE ),
			array_values( SecretsStorageProvisioner::auto_provision_failure_templates() )
		);
		foreach ( $sentences as $sentence ) {
			if ( WebhookDisplayModel::link_sentence( $sentence, null, false ) === $message ) {
				return WebhookDisplayModel::link_sentence( $sentence, $storage_url, true, false );
			}
		}

		return esc_html( $message );
	}

	private function storage_unavailable_error(): string {
		$translated = WebhookDisplayModel::link_sentence( self::storage_unavailable_sentence(), null, false );

		return 1 === preg_match( '/[^\p{Z}\p{C}\s]/u', $translated )
			? $translated
			: WebhookDisplayModel::link_sentence( self::STORAGE_UNAVAILABLE_TEMPLATE, null, false );
	}

	private function bounded_interaction_error( string $error, bool $storage_unavailable ): string {
		if ( 1 === preg_match( '/[^\p{Z}\p{C}\s]/u', $error )
			&& strlen( $error ) <= 255
			&& 1 !== preg_match( '/[\x00-\x1F\x7F]/', $error ) ) {
			return $error;
		}
		$clean = trim( (string) preg_replace( '/[\x00-\x1F\x7F]+/', ' ', $error ) );
		if ( 1 === preg_match( '/[^\p{Z}\p{C}\s]/u', $clean ) && strlen( $clean ) <= 255 ) {
			return $clean;
		}
		if ( $storage_unavailable ) {
			return WebhookDisplayModel::link_sentence( self::STORAGE_UNAVAILABLE_TEMPLATE, null, false );
		}
		$truncated = 1 === preg_match(
			'/\A(?:[\x00-\x7F]|[\xC2-\xDF][\x80-\xBF]|\xE0[\xA0-\xBF][\x80-\xBF]|[\xE1-\xEC\xEE\xEF][\x80-\xBF]{2}|\xED[\x80-\x9F][\x80-\xBF]|\xF0[\x90-\xBF][\x80-\xBF]{2}|[\xF1-\xF3][\x80-\xBF]{3}|\xF4[\x80-\x8F][\x80-\xBF]{2})*/',
			substr( $clean, 0, 252 ),
			$match
		)
			? trim( $match[0] )
			: '';

		return 1 === preg_match( '/[^\p{Z}\p{C}\s]/u', $truncated )
			? $truncated . '...'
			: __( 'Booster could not complete the credential request.', 'ran-booster' );
	}

	private function record_failure( \Throwable $exception, string $operation, string $step, ?string $error, ?string $feedback_key = null ): string {
		$error ??= __( 'Booster could not complete the credential request.', 'ran-booster' );
		$this->dashboard->add_failure_message(
			new \WP_Error(
				'ran_booster_credentials_error',
				$error,
				null !== $feedback_key ? array( 'feedback' => $feedback_key ) : ''
			),
			$exception,
			array(
				'operation' => $operation,
				'step'      => $step,
			)
		);

		return $error;
	}

	private function failure_field( \Throwable $exception, string $action = '' ): ?string {
		if ( $exception instanceof CredentialRequestException ) {
			return $exception->field;
		}
		if ( 'save-access-profile' === $action && $exception instanceof InvalidCredentialInput ) {
			return match ( $exception->reason ) {
				InvalidCredentialInput::INVALID_SECRET_SHAPE     => 'secret',
				InvalidCredentialInput::CREDENTIAL_KIND_MISMATCH => 'kind',
				InvalidCredentialInput::INVALID_CONFIGURATION    => 'Enter the credential secret again when changing a host setting.' === $exception->getMessage() ? 'secret' : null,
				default                                          => null,
			};
		}
		if ( $exception instanceof InvalidWebhookInput ) {
			return match ( $exception->reason ) {
				InvalidWebhookInput::INVALID_SECRET   => 'secret',
				InvalidWebhookInput::INVALID_TARGET,
				InvalidWebhookInput::DUPLICATE_TARGET => 'target',
				default                               => null,
			};
		}

		return null;
	}

	private function input_error( \Throwable $exception ): ?string {
		return $exception instanceof CredentialRequestException
			|| $exception instanceof InvalidCredentialInput
			|| $exception instanceof InvalidWebhookInput
				? $exception->getMessage()
				: null;
	}

	/** @param array<string, mixed> $request Untrusted request fields, validated before use. */
	private function provider_code( #[\SensitiveParameter] array $request ): ProviderCode {
		try {
			if ( ! is_string( $request['provider'] ?? null ) ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed translated failure text is escaped by the controller response boundary, not when thrown.
				throw new CredentialRequestException( __( 'Choose a supported Git provider.', 'ran-booster' ) );
			}
			$provider = ProviderCode::parse( wp_unslash( $request['provider'] ) );
			$this->providers->get( $provider );

			return $provider;
		} catch ( \Throwable ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed translated failure text is escaped by the controller response boundary, not when thrown.
			throw new CredentialRequestException( __( 'Choose a supported Git provider.', 'ran-booster' ) );
		}
	}

	protected function respond_to_htmx_public_lookup_profile( string $provider, ?string $message, ?string $error, int $status ): never {
		status_header( $status );
		if ( null !== $message ) {
			AdminHttpTransport::emit_success_trigger( $message );
		}
		echo $this->dashboard->render_public_lookup_profile_region( $provider, $error ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Core-owned, escaped view fragment.
		exit;
	}

	protected function respond_to_htmx_credential_validation( string $credential_id, ?string $message, ?string $error, int $status ): never {
		status_header( $status );
		if ( null !== $message ) {
			AdminHttpTransport::emit_success_trigger( $message );
		}
		$credential_health_id          = $credential_id;
		$credential_validation_message = $message;
		$credential_validation_error   = $error;
		$credential_health_label       = __( 'Expiry unknown', 'ran-booster' );
		$credential_health_label_oob   = true;
		try {
			$provider = $this->validation_response_provider;
			if ( null !== $provider ) {
				try {
					$profile = $this->secrets->credential_profiles( $provider )[ $credential_id ] ?? null;
				} catch ( SecretsStorageUnavailable ) {
					$profile = SecretsFile::CONSTANT_PROFILE === $credential_id
						? $this->secrets->constant_credential_profile( $provider )
						: null;
				}
				if ( is_array( $profile ) ) {
					$credential_health_label = ( new CredentialExpiryReminder( $this->providers, $this->secrets, $this->expiry_observations ) )->status( $provider->value, $profile )['badge_label'];
				}
			}
		} catch ( \Throwable $failure ) {
			BoosterLogger::log_exception(
				'credential expiry badge projection failed after validation',
				$failure,
				array_filter(
					array(
						'operation' => 'credential_validation',
						'provider'  => $this->validation_response_provider?->value,
						'step'      => 'credential_expiry_badge',
					)
				)
			);
			// The validation result remains useful even when expiry cannot be read back.
		}
		// The result fills its own row; the Health cell's short label is replaced out of band.
		require dirname( __DIR__, 2 ) . '/views/provider-credential-health.php';
		require dirname( __DIR__, 2 ) . '/views/provider-credential-health-label.php';
		$this->terminate_htmx_response();
	}

	protected function respond_to_htmx_credential_validation_expired( string $credential_id, string $error ): never {
		$this->emit_htmx_status( 422 );
		$credential_health_id          = $credential_id;
		$credential_validation_message = null;
		$credential_validation_error   = $error;
		require dirname( __DIR__, 2 ) . '/views/provider-credential-health.php';
		$this->terminate_htmx_response();
	}

	/** @param array<string, mixed> $request Untrusted request fields. */
	private function profile_error_region( string $action, #[\SensitiveParameter] array $request ): ?string {
		if ( 'save-webhook-profile' === $action && 'manual_setup' === ( $request['form_source'] ?? null ) ) {
			return self::MANUAL_WEBHOOK_ERROR_REGION;
		}

		return self::PROFILE_ERROR_REGIONS[ $action ] ?? null;
	}

	/** Build an allowlisted canonical return URL for no-JS PRG provider redirects. */
	private function provider_return_url( ProviderCode $provider, string $view ): string {
		$args = array(
			'page' => 'ran-booster',
			'tab'  => $provider->value,
		);
		if ( 'overview' !== $view ) {
			$args['view'] = $view;
		}
		$base = is_multisite() ? network_admin_url( 'admin.php' ) : admin_url( 'admin.php' );

		return add_query_arg( array_map( 'rawurlencode', $args ), $base );
	}

	protected function redirect_native_success( string $url ): void {
		wp_safe_redirect( $url );
		$this->terminate_htmx_response();
	}

	/** Render the manual webhook setup modal fragment (read-only when CredentialAuthority is not held). */
	private function render_manual_setup_fragment( ProviderCode $provider, string $repository_id ): ?string {
		$metadata = $this->providers->metadata()[ $provider->value ] ?? null;
		try {
			$instance = $this->providers->get( $provider );
		} catch ( \Throwable ) {
			return null;
		}
		if ( ! $metadata instanceof ProviderMetadata || ! $instance instanceof WebhookNormalizer ) {
			return null;
		}
		$profiles           = array();
		$repository_profile = null;
		$can_save_secret    = false;
		$save_disabled      = '';
		$scheme             = '';
		try {
			$policy = $instance->get_webhook_policy();
			if ( $policy instanceof WebhookVerificationSchemePolicy && WebhookVerificationSchemePolicy::STANDARD_WEBHOOKS === $policy->get_verification_scheme() ) {
				$scheme = WebhookVerificationSchemePolicy::STANDARD_WEBHOOKS;
			}
		} catch ( \Throwable ) {
			$scheme = '';
		}
		if ( CredentialAuthority::held() ) {
			$scope_labels = array_column( $metadata->admin->webhook_scopes ?? array(), 'label', 'code' );
			try {
				$matched            = WebhookReadiness::applicable_webhook_profiles( $repository_id, $repository_id, $this->secrets->webhook_profiles( $provider ), $scope_labels );
				$profiles           = $matched['profiles'];
				$repository_profile = $matched['replaceable_repository_profile'];
				$has_repo           = array() !== array_filter( $profiles, static fn ( array $item ): bool => ! empty( $item['is_repository'] ) );
				$save_disabled      = PackageMutationGuard::file_mods_disabled() ? __( 'This site does not allow file changes, so Booster cannot change saved credentials.', 'ran-booster' ) : '';
				$can_save_secret    = '' === $save_disabled && isset( $scope_labels['repository'] ) && ( null !== $repository_profile || ! $has_repo );
			} catch ( \Throwable ) {
				unset( $matched );
			}
		}
		$vals         = wp_json_encode(
			array(
				'ran_booster_interaction[operation]' => 'core:save-webhook-profile',
				'ran_booster_interaction[target]'    => self::TARGET_KEY,
			)
		);
		$manual_setup = array(
			'provider_code'               => $provider->value,
			'provider_label'              => $metadata->label,
			'repository'                  => $repository_id,
			'webhooks_url'                => null,
			'payload_url'                 => function_exists( 'rest_url' ) ? (string) rest_url( 'ran-booster/v1/webhooks/' . $provider->value ) : '',
			'event'                       => __( 'Push events', 'ran-booster' ),
			'profiles'                    => $profiles,
			'selected_profile_id'         => $profiles[0]['id'] ?? '',
			'repository_profile'          => $repository_profile,
			'can_save_secret'             => $can_save_secret,
			'save_disabled_reason'        => $save_disabled,
			'storage_setup_on_save'       => false,
			'interaction_values'          => is_string( $vals ) ? $vals : '{}',
			'field_prefix'                => 'ran-booster-manual-webhook',
			'webhook_verification_scheme' => $scheme,
		);
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider/manual-setup.php';
		$inner = trim( (string) ob_get_clean() );

		return '' === $inner ? null : '<div class="ran-booster-credential-dialog-host" data-provider-modal="manual-setup" data-dialog-title="' . esc_attr( __( 'Manual setup', 'ran-booster' ) ) . '" hx-history="false">' . $inner . '</div>';
	}

	/**
	 * Collect field-level validation errors for HTMX provider profile saves without echoing secrets.
	 *
	 * @param array<string, mixed> $request Untrusted POST request fields.
	 * @return array<string, string>
	 */
	private function collect_profile_validation_errors( string $action, ProviderCode $provider, ?string $id, #[\SensitiveParameter] array $request ): array {
		$admin = $this->providers->metadata()[ $provider->value ]->admin ?? null;
		if ( null === $admin ) {
			return array();
		}
		$errors        = array();
		$secret        = trim( self::request_string( $request, 'secret' ) );
		$label_missing = '' === trim( sanitize_text_field( self::request_string( $request, 'label' ) ) );
		if ( 'save-webhook-profile' === $action ) {
			$is_manual = 'manual_setup' === ( $request['form_source'] ?? null );
			if ( ! $is_manual ) {
				if ( $label_missing ) {
					$errors['label'] = __( 'Enter a label for this credential.', 'ran-booster' );
				}
				$scope_meta = $admin->get_webhook_scope( sanitize_key( self::request_string( $request, 'scope' ) ) );
				if ( null === $scope_meta ) {
					$errors['scope'] = __( 'Choose a supported webhook secret scope.', 'ran-booster' );
				} elseif ( $scope_meta->requires_target && '' === trim( sanitize_text_field( self::request_string( $request, 'target' ) ) ) ) {
					$errors['target'] = __( 'Enter the target for this webhook secret scope.', 'ran-booster' );
				}
			}
			if ( ( null === $id || $is_manual ) && '' === $secret ) {
				$errors['secret'] = __( 'Enter the webhook secret.', 'ran-booster' );
			} elseif ( '' !== $secret && ( strlen( $secret ) < 32 || strlen( $secret ) > 512 || 1 === preg_match( '/[\x00-\x1F\x7F]/', $secret ) ) ) {
				$errors['secret'] = __( 'Enter a webhook secret containing 32 to 512 bytes without control characters.', 'ran-booster' );
			}
			return $errors;
		}
		if ( $label_missing ) {
			$errors['label'] = __( 'Enter a label for this credential.', 'ran-booster' );
		}
		$kind      = sanitize_key( self::request_string( $request, 'kind' ) );
		$kind_meta = $admin->get_credential_kind( $kind );
		if ( null === $kind_meta ) {
			$errors['kind'] = __( 'Choose a supported credential type.', 'ran-booster' );
		}
		$expiry_error = $this->validate_access_expiry( $provider, $id, $secret, $request );
		if ( null !== $expiry_error ) {
			$errors['expires_on'] = $expiry_error;
		}
		$submitted_config = is_array( $request['configuration'] ?? null ) ? wp_unslash( $request['configuration'] ) : array();
		$configuration    = array();
		foreach ( $kind_meta->fields ?? array() as $field ) {
			$raw_val                      = $submitted_config[ $field->key ] ?? '';
			$val                          = is_string( $raw_val ) ? ( 'url' === $field->type ? trim( $raw_val, ' ' ) : sanitize_text_field( $raw_val ) ) : '';
			$configuration[ $field->key ] = $val;
			$err_key                      = 'configuration.' . $field->key;
			if ( $field->required && '' === trim( $val ) ) {
				$errors[ $err_key ] = __( 'Complete every required credential field.', 'ran-booster' );
			} elseif ( 'email' === $field->type && '' !== $val && false === filter_var( $val, FILTER_VALIDATE_EMAIL ) ) {
				$errors[ $err_key ] = __( 'Enter a valid account email address.', 'ran-booster' );
			} elseif ( 'url' === $field->type && '' !== $val && ! CredentialProfileService::is_valid_credential_url( $val ) ) {
				$errors[ $err_key ] = __( 'Enter a valid URL.', 'ran-booster' );
			}
		}
		if ( null === $id && '' === $secret ) {
			$errors['secret'] = __( 'Enter the credential secret.', 'ran-booster' );
		} elseif ( null !== $id && '' === $secret && null !== $kind_meta ) {
			try {
				$existing = $this->secrets->credential_profiles( $provider )[ $id ] ?? null;
			} catch ( \Throwable ) {
				$existing = null;
			}
			if ( is_array( $existing ) && $this->host_settings_changed( $admin, $existing, $kind, $configuration ) ) {
				$errors['secret'] = __( 'Enter the credential secret again when changing a host setting.', 'ran-booster' );
			}
		}
		return $errors;
	}

	/** @param array<string, mixed> $request */
	private function validate_access_expiry( ProviderCode $provider, ?string $id, #[\SensitiveParameter] string $secret, #[\SensitiveParameter] array $request ): ?string {
		$self_destruct = '1' === ( $request['self_destruct'] ?? null );
		if ( array_key_exists( 'expires_on', $request ) && ! is_string( $request['expires_on'] ) ) {
			return __( 'Enter a valid expiry / removal date.', 'ran-booster' );
		}
		$expiry = trim( self::request_string( $request, 'expires_on' ) );
		if ( '' === $expiry ) {
			return $self_destruct ? __( 'Enter an expiry / removal date before enabling automatic removal.', 'ran-booster' ) : null;
		}
		if ( 1 !== preg_match( '/\A(\d{4})-(\d{2})-(\d{2})\z/D', $expiry, $parts ) || ! checkdate( (int) $parts[2], (int) $parts[3], (int) $parts[1] ) ) {
			return __( 'Enter a valid expiry / removal date.', 'ran-booster' );
		}
		if ( null !== $id && '' === $secret ) {
			try {
				$obs = $this->expiry_observations->get( $provider->value, $id )['provider_expires_at'] ?? null;
				if ( is_string( $obs ) && '' !== $obs && $expiry > substr( $obs, 0, 10 ) ) {
					return __( 'The expiry / removal date cannot be later than the expiry reported by the Git provider.', 'ran-booster' );
				}
			} catch ( \Throwable ) {
				unset( $obs );
			}
		}
		return $self_destruct && $expiry < gmdate( 'Y-m-d' ) ? __( 'The automatic removal date must be today or a future date (UTC).', 'ran-booster' ) : null;
	}

	/**
	 * @param array<string, mixed>  $existing_profile
	 * @param array<string, string> $configuration
	 */
	private function host_settings_changed( \RAN\RepositoryProvider\Admin\ProviderAdminMetadata $admin, array $existing_profile, string $kind, array $configuration ): bool {
		$existing_kind = is_string( $existing_profile['kind'] ?? null ) ? $existing_profile['kind'] : '';
		$collect       = static function ( ?\RAN\RepositoryProvider\Admin\CredentialKindMetadata $meta, array $cfg ): array {
			$out = array();
			foreach ( $meta->fields ?? array() as $field ) {
				if ( $field->host_determining && is_string( $cfg[ $field->key ] ?? null ) && '' !== trim( $cfg[ $field->key ] ) ) {
					$out[ $field->key ] = trim( $cfg[ $field->key ] );
				}
			}
			return $out;
		};
		$prev          = $collect( $admin->get_credential_kind( $existing_kind ), is_array( $existing_profile['configuration'] ?? null ) ? $existing_profile['configuration'] : array() );
		$next          = $collect( $admin->get_credential_kind( $kind ), $configuration );
		return ( array() !== $prev || array() !== $next ) && ( $existing_kind !== $kind || $prev !== $next );
	}

	/**
	 * @param array<string, mixed> $request
	 * @return array<string, string> Map of field name to control ID (error slot ID is `<control_id>-error`).
	 */
	private function profile_error_controls( string $action, ProviderCode $provider, #[\SensitiveParameter] array $request ): array {
		if ( 'delete-access-profile' === $action || 'swap-access-profile' === $action ) {
			return array( 'replacement_id' => 'delete-access-profile' === $action ? 'ran-booster-delete-access-replacement' : 'ran-booster-swap-access-replacement' );
		}
		if ( 'save-webhook-profile' === $action ) {
			return 'manual_setup' === ( $request['form_source'] ?? null )
				? array( 'secret' => 'ran-booster-manual-webhook-secret' )
				: array(
					'label'  => 'ran-booster-webhook-label',
					'scope'  => 'ran-booster-webhook-scope',
					'target' => 'ran-booster-webhook-target',
					'secret' => 'ran-booster-webhook-secret',
				);
		}
		$controls = array(
			'label'      => 'ran-booster-access-label',
			'kind'       => 'ran-booster-access-kind',
			'expires_on' => 'ran-booster-access-expires-on',
		);
		foreach ( $this->providers->metadata()[ $provider->value ]->admin->credential_kinds ?? array() as $kind_meta ) {
			foreach ( $kind_meta->fields as $field ) {
				$controls[ 'configuration.' . $field->key ] ??= 'ran-booster-access-config-' . strtolower( (string) preg_replace( '/[^a-zA-Z0-9_-]/', '', $field->key ) );
			}
		}
		$controls['secret'] = 'ran-booster-access-secret';
		return $controls;
	}

	/**
	 * Emit HTTP 422 targeting the error region plus hx-swap-oob ValidityIndicator slots without echoing secrets.
	 *
	 * @param array<string, string> $field_errors
	 * @param array<string, mixed>  $request
	 */
	protected function respond_to_htmx_validation_errors( string $action, ProviderCode $provider, string $error_region_id, array $field_errors, #[\SensitiveParameter] array $request = array() ): never {
		$this->emit_htmx_status( 422 );
		foreach ( self::NO_STORE_HEADERS + array(
			'HX-Retarget' => '#' . $error_region_id,
			'HX-Reselect' => 'unset',
			'HX-Reswap'   => 'outerHTML',
		) as $header_name => $header_value ) {
			$this->emit_htmx_header( $header_name, $header_value );
		}
		$controls = $this->profile_error_controls( $action, $provider, $request );
		if ( 1 === count( $field_errors ) ) {
			$only_field   = (string) array_key_first( $field_errors );
			$only_message = $field_errors[ $only_field ];
			$html         = NonceField::scoped_error_notice_markup( $error_region_id, $only_message, $only_field, 'interaction_validation_failure', self::storage_error_html( $only_message ) );
		} else {
			$items = '';
			foreach ( $field_errors as $field_name => $field_message ) {
				$cid    = $controls[ $field_name ] ?? '';
				$items .= '' !== $cid ? '<li data-field-id="' . esc_attr( $cid ) . '"><a href="#' . esc_attr( $cid ) . '">' . esc_html( $field_message ) . '</a></li>' : '<li>' . esc_html( $field_message ) . '</li>';
			}
			$html = AdminNotice::markup(
				'error',
				'<p data-ran-booster-ui-notice-primary>' . esc_html__( 'Review the highlighted fields before saving.', 'ran-booster' ) . '</p><ul data-ran-booster-field-error-summary>' . $items . '</ul>',
				array(
					'id'         => $error_region_id,
					'global'     => true,
					'attributes' => array(
						'data-ran-booster-admin-mutation-error' => true,
						'data-ran-booster-validation-summary' => '1',
						'tabindex' => '-1',
					),
				)
			);
		}
		foreach ( $controls as $field_name => $control_id ) {
			$msg   = $field_errors[ $field_name ] ?? '';
			$html .= NoticeIcon::validity_indicator_markup( $control_id . '-error', $msg, $field_name, '' === $msg, attributes: array( 'hx-swap-oob' => 'outerHTML' ) );
		}
		echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Primary notice and every OOB ValidityIndicator slot escape their attributes and text.
		$this->terminate_htmx_response();
	}

	protected function respond_to_htmx_error( int $status, string $message, ?string $error_region_id = null, ?string $error_field = null, ?string $feedback_key = null ): never {
		\RAN\Admin\Component\NonceField::respond_htmx_error(
			$status,
			$message,
			$error_region_id,
			$this->emit_htmx_status( ... ),
			$this->emit_htmx_header( ... ),
			$this->terminate_htmx_response( ... ),
			$error_field,
			$feedback_key,
			self::storage_error_html( $message )
		);
	}

	protected function emit_htmx_status( int $status ): void {
		status_header( $status );
	}

	protected function emit_htmx_header( string $name, string $value ): void {
		header( $name . ': ' . $value );
	}

	protected function terminate_htmx_response(): never {
		exit;
	}
}
