<?php
/**
 * Admin controller for Git provider credential and webhook profile mutations.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Admin;

use RAN\Dashboard;
use RAN\Deployment\PackageMutationGuard;
use RAN\Logging\BoosterLogger;
use RAN\RepositoryProvider\{Admin\ProviderAdminMetadata, CredentialValidationResult, CredentialValidator, InvalidCredentialInput, InvalidWebhookInput, ProviderCode, ProviderRegistry, RepositoryBrowser, UnsupportedProviderCapability, WebhookNormalizer};
use RAN\Secrets\{SecretsFile, SecretsStorageProvisioner, SecretsStorageUnavailable};
use RAN\Storage\CredentialUsageReader;
use RAN\WordPress\WordPressUpdaterLock;
use RAN\Admin\Interaction\{CoreAdminInteractionFacade, SignedAdminInteractionRequest};

/** @internal Core provider-profile request and response owner. */
class ProviderProfileAdminController {
	public const TARGET_KEY                    = 'core_provider_profiles';
	public const TARGET_SELECTOR               = '#ran-booster-provider-profile-region';
	public const ROTATED_SECRET                = 'ran_booster_rotated_secret';
	public const ROTATED_SECRET_NONCE          = 'ran_booster_rotated_secret_nonce';
	public const DEFAULT_PUBLIC_REPLACEMENT    = ':default';
	public const MANUAL_WEBHOOK_ERROR_REGION   = 'ran-booster-manual-webhook-profile-error';
	private const STORAGE_UNAVAILABLE_FALLBACK = 'Encrypted credential storage is unavailable. Open Secure credential storage in Settings to set it up or repair it.';
	private const PROFILE_ERROR_REGIONS        = array(
		'save-access-profile'    => 'ran-booster-access-profile-error',
		'swap-access-profile'    => 'ran-booster-swap-access-profile-error',
		'delete-access-profile'  => 'ran-booster-delete-access-profile-error',
		'save-webhook-profile'   => 'ran-booster-webhook-profile-error',
		'delete-webhook-profile' => 'ran-booster-delete-webhook-profile-error',
	);
	private RepositoryBranchCheckEvidenceStore $branch_check_evidence;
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
	 * Whether a candidate URL string embeds authority userinfo (`user`, `pass`, or `@` before path/query/fragment).
	 */
	private static function url_has_credentials( string $value ): bool {
		$trimmed = trim( $value );
		if ( '' === $trimmed ) {
			return false;
		}
		if ( 1 === preg_match( '/\A[a-z][a-z0-9+.-]*:\/\/[^\/?#]*@/i', $trimmed )
			|| 1 === preg_match( '/\A\/\/[^\/?#]*@/', $trimmed ) ) {
			return true;
		}
		$parts = wp_parse_url( $trimmed );

		return is_array( $parts ) && ( array_key_exists( 'user', $parts ) || array_key_exists( 'pass', $parts ) );
	}

	/**
	 * Validate a non-empty HTTP(S) credential field URL without percent-stripping sanitize_text_field().
	 *
	 * @internal Shared between controller validation, native error drafts, and profile projections.
	 */
	public static function is_valid_credential_url( string $value ): bool {
		if ( '' === $value
			|| 1 !== preg_match( '//u', $value )
			|| 1 === preg_match( '/[\x00-\x1F\x7F\s]/', $value )
			|| self::url_has_credentials( $value ) ) {
			return false;
		}
		$parts = wp_parse_url( $value );

		return false !== filter_var( $value, FILTER_VALIDATE_URL )
			&& is_array( $parts )
			&& in_array( strtolower( (string) ( $parts['scheme'] ?? '' ) ), array( 'http', 'https' ), true )
			&& '' !== (string) ( $parts['host'] ?? '' );
	}

	/**
	 * Sanitize a submitted credential URL for native error-draft echo without stripping percent-escapes,
	 * preserving only URLs accepted by is_valid_credential_url().
	 *
	 * @internal
	 */
	public static function sanitize_draft_url_field( string $value ): string {
		$trimmed = trim( $value, ' ' );

		return self::is_valid_credential_url( $trimmed ) ? $trimmed : '';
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
		private ManagedPackageWebhookAuthorityResolver $webhook_authorities,
		private WordPressUpdaterLock $updater_lock,
		private CredentialUsageReader $credential_usage,
		private PublicRepositoryLookupProfileStore $public_lookup_profiles,
		private CredentialExpiryObservationStore $expiry_observations,
		private ?CoreAdminInteractionFacade $interaction = null,
		?RepositoryBranchCheckEvidenceStore $branch_check_evidence = null,
		private ?\RAN\Activity\ActivityStore $activity = null,
		private ?SecretsStorageProvisioner $secrets_storage = null
	) {

		$this->branch_check_evidence = $branch_check_evidence ?? new RepositoryBranchCheckEvidenceStore();
		$this->expiry_observations->read_material_tags_with( $this->secrets->credential_material_tag( ... ) );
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
			|| ( '' !== $normalized_id && 1 !== preg_match( '/\A[A-Za-z0-9_-]{3,64}\z/D', $normalized_id ) ) ) {
			return 'ran-booster-credential|invalid|' . hash(
				'sha256',
				implode( "\0", array( $action, $provider, $normalized_id ) )
			);
		}
		$parts = array( 'ran-booster-credential', $operation, $provider );
		if ( '' !== $normalized_id ) {
			$parts[] = $normalized_id;
		}

		return implode( '|', $parts );
	}

	/**
	 * Build the provider-bound WordPress nonce action for saving a provider's default public lookup profile.
	 */
	public static function public_lookup_nonce_action( string $provider ): string {
		if ( 1 !== preg_match( '/\A[a-z][a-z0-9-]{0,31}\z/D', $provider ) ) {
			return 'ran-booster-save-public-lookup-profile|invalid|' . hash( 'sha256', $provider );
		}

		return 'ran-booster-save-public-lookup-profile|' . $provider;
	}

	/**
	 * Derive the expected target-bound nonce action from an untrusted admin request.
	 *
	 * @param array<string, mixed> $request Untrusted request fields.
	 */
	private static function request_nonce_action( string $action, array $request ): string {
		$provider = is_string( $request['provider'] ?? null )
			? wp_unslash( $request['provider'] )
			: '';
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
	public function manage_credential_profiles( array $request ): void {
		$action       = is_string( $request['action'] ?? null ) ? $request['action'] : '';
		$error_region = $this->profile_error_region( $action, $request );
		$this->authorize( self::request_nonce_action( $action, $request ), $error_region );
		$interaction_request = null;
		$rotated_webhook     = null;
		$saved_credential_id = null;
		$return_url          = null;
		$message             = '';
		$provider            = null;
		$id                  = null;
		try {
			$provider = $this->provider_code( $request );
			if ( null !== $this->interaction ) {
				$interaction_request = $this->interaction->provider_profile_request( $action, $provider->value, array(), $error_region );
			}
			if ( PackageMutationGuard::file_mods_disabled() ) {
				BoosterLogger::log(
					'Credential change refused.',
					array(
						'operation'    => 'credential_profile',
						'outcome_code' => 'file_mods_disallowed',
					)
				);
				if ( in_array( $action, array( 'save-access-profile', 'save-webhook-profile' ), true ) && null === $this->secrets->path() ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed translated failure text is escaped by the controller response boundary, not when thrown.
					throw new CredentialRequestException(
						/* translators: Keep under 255 bytes (signed interaction notice cap). */
						__( 'Nothing was saved. This site does not allow file changes, so Booster cannot set up encrypted storage. Open Secure credential storage in Settings for manual setup instructions.', 'ran-booster' )
					);
				}
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed translated failure text is escaped by the controller response boundary, not when thrown.
				throw new CredentialRequestException( __( 'This site does not allow file changes, so Booster cannot change saved credentials.', 'ran-booster' ) );
			}
			$id        = $this->profile_id( $request );
			$confirmed = '1' === ( $request['confirmed'] ?? null );
			if ( 'swap-access-profile' === $action ) {
				if ( ! $confirmed ) {
					$this->require_swap_confirmation( $provider, $id );
					return;
				}
				$message = $this->swap_access_profile(
					$provider,
					$id,
					$this->replacement_profile_id( $request ),
					'1' === ( $request['transfer_public_lookup'] ?? null )
				);
			} elseif ( 'delete-access-profile' === $action ) {
				if ( ! $confirmed ) {
					$this->require_delete_confirmation( $provider, 'delete-credential', $id );
					return;
				}
				$message = $this->delete_access_profile(
					$provider,
					$id,
					$this->replacement_profile_id( $request ),
					'1' === ( $request['transfer_public_lookup'] ?? null )
				);
			} elseif ( 'delete-webhook-profile' === $action ) {
				if ( ! $confirmed ) {
					$this->require_delete_confirmation( $provider, 'delete-webhook-secret', $id );
					return;
				}
				$message = $this->delete_webhook_profile( $provider, $id );
			} else {
				$label = is_string( $request['label'] ?? null )
					? sanitize_text_field( wp_unslash( $request['label'] ) )
					: '';
				if ( '' === trim( $label ) ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed translated failure text is escaped by the controller response boundary, not when thrown.
					throw new CredentialRequestException( __( 'Enter a label for this credential.', 'ran-booster' ), field: 'label' );
				}
				$message = 'save-access-profile' === $action
					? $this->save_access_profile( $request, $provider, $id, $label, $saved_credential_id )
					: $this->save_webhook_profile( $request, $provider, $id, $label, $rotated_webhook );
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
		if ( null !== $return_url ) {
			$this->complete_install_return( $return_url, $message );
		}
		$this->complete_mutation( $message, $interaction_request );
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
				throw new CredentialRequestException( __( 'Choose a repository credential to validate.', 'ran-booster' ) );
			}
			$result = $this->check_credential( $provider, $id );
			if ( null === $result ) {
				throw new CredentialRequestException( __( 'Credential validation is unavailable for this Git provider.', 'ran-booster' ) );
			}
			if ( $result->is_valid() ) {
				$message = __( 'Repository credential validated successfully.', 'ran-booster' );

				if ( ! $htmx_request ) {
					$this->dashboard->add_message( $message );
				}
			} else {
				$error = $result->get_display_message();
				if ( null === $error ) {
					throw new \LogicException( 'Invalid credential validation results require a core display message.' );
				}

				if ( $htmx_request ) {
					$status = 422;
				} else {
					$this->dashboard->add_message( new \WP_Error( 'ran_booster_credential_validation_error', $error ) );
				}
			}
		} catch ( \Throwable $exception ) {
			$error  = $this->record_failure( $exception, 'validate-access-profile', 'credential_validation', $this->input_error( $exception ) );
			$status = $exception instanceof CredentialRequestException ? 422 : 500;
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
				is_string( $id ) && '' !== $id ? 'ran-booster-credential-validation-error-' . $id : null
			);
		}
	}

	/**
	 * Check a saved credential with its provider, with its Activity entry, failure log and expiry record.
	 * Returns null when the provider cannot check credentials.
	 */
	private function check_credential( ProviderCode $provider, string $id ): ?CredentialValidationResult {
		try {
			$validator = $this->providers->require_capability( $provider, CredentialValidator::class );
		} catch ( UnsupportedProviderCapability ) {
			return null;
		}
		$activity_id = $this->begin_credential_activity( $provider, $id );
		// A result is recorded only for the material that was checked; the tag is read before the provider call.
		try {
			$material_tag = $this->secrets->credential_material_tag( $provider, $id );
		} catch ( \Throwable ) {
			$material_tag = null;
		}
		try {
			$result = $validator->validate_credential( $id );
		} catch ( \Throwable $failure ) {
			// A throwing validator must not leave its row in progress.
			$this->complete_credential_activity( $activity_id, null );
			throw $failure;
		}
		$this->complete_credential_activity( $activity_id, $result );
		if ( null !== $result->failure ) {
			BoosterLogger::log_failure(
				'credential validation failed',
				$result->failure,
				array(
					'operation' => 'credential_validation',
					'provider'  => $provider->value,
				)
			);
		}
		if ( $result->is_valid() && null !== $result->expiry ) {
			$skipped = 'material_tag_unavailable';
			if ( null !== $material_tag ) {
				$current = $this->expiry_observations->record_provider_expiry(
					$provider->value,
					$id,
					$result->expiry,
					gmdate( 'Y-m-d\\TH:i:s\\Z' ),
					$material_tag
				);
				// A configured constant is read-only, and validation never writes the sidecar while file changes are disallowed.
				if ( SecretsFile::CONSTANT_PROFILE !== $id && $result->expiry->is_known() && is_string( $result->expiry->expires_at ) && ! PackageMutationGuard::file_mods_disabled() ) {
					$current = $this->secrets->record_credential_provider_expiry(
						$provider,
						$id,
						substr( $result->expiry->expires_at, 0, 10 ),
						$material_tag
					) && $current;
				}
				$skipped = $current ? null : 'material_tag_changed';
			}
			if ( null !== $skipped ) {
				BoosterLogger::log(
					'Credential validation result not recorded.',
					array(
						'operation'    => 'credential_validation',
						'outcome_code' => $skipped,
					)
				);
			}
		}
		return $result;
	}

	/** The save stands whatever the check finds; the notice reports both. */
	private function with_check_result( string $message, ProviderCode $provider, string $id ): string {
		try {
			$result = $this->check_credential( $provider, $id );
			if ( null === $result ) {
				return $message;
			}
			$expires_at = $result->expiry?->expires_at;
			if ( ! $result->is_valid() ) {
				$check = (string) $result->get_display_message();
			} elseif ( is_string( $expires_at ) ) {
				/* translators: %s is the credential expiry date formatted in the site's date format. */
				$check = sprintf( __( 'It expires on %s.', 'ran-booster' ), PackageStatusProjection::format_site_date( $expires_at, true ) );
			} else {
				/* translators: %s is the Git provider name. */
				$check = sprintf( __( '%s accepted it but did not report an expiry date.', 'ran-booster' ), $this->providers->get( $provider )->get_metadata()->label );
			}
		} catch ( \Throwable $failure ) {
			BoosterLogger::log_exception(
				'credential check after save failed',
				$failure,
				array(
					'operation' => 'credential_validation',
					'provider'  => $provider->value,
				)
			);
			$check = __( 'Booster could not check it with the Git provider. Use Validate to try again.', 'ran-booster' );
		}
		return $this->bounded_interaction_error( $message . ' ' . $check, false );
	}

	private function begin_credential_activity( ProviderCode $provider, string $id ): ?int {
		return $this->activity?->begin(
			$provider->value,
			new \RAN\Activity\ActivityRequest( 'credential.validate' ),
			array(
				'subject_type'     => 'provider',
				'subject_identity' => $provider->value,
				'adoption_token'   => null,
				'context'          => $this->branch_check_evidence->credential_context( $provider->value, $id ),
				'purpose'          => null,
				'provenance'       => 'core',
				'actor'            => get_current_user_id(),
			)
		);
	}

	/** Record validation evidence only; this does not claim expiry settings were saved. */
	private function complete_credential_activity( ?int $id, ?CredentialValidationResult $result ): void {
		if ( null === $id ) {
			return;
		}
		$status = match ( $result?->reason ) {
			'valid' => 'succeeded',
			'invalid' => 'rejected',
			default => 'failed',
		};
		$facts = array(
			'expiry_state' => null === $result?->expiry ? 'not_reported' : ( $result->expiry->is_known() ? 'known' : 'unknown' ),
			'expires_at'   => $result?->expiry?->expires_at,
		);
		if ( null !== $result?->failure?->source_code ) {
			$facts['source_code'] = $result->failure->source_code;
		}
		$this->activity?->complete(
			$id,
			$status,
			'credential.' . ( $result->reason ?? 'validation_failed' ),
			facts: $facts
		);
	}

	/** @param array<string, mixed> $request Untrusted request fields, validated before use. */
	public function manage_public_lookup_profile( array $request, bool $htmx_request ): void {
		$provider_input = is_string( $request['provider'] ?? null )
			? wp_unslash( $request['provider'] )
			: '';
		$this->authorize(
			self::public_lookup_nonce_action( $provider_input ),
			'ran-booster-public-lookup-profile-error'
		);
		$provider = null;
		$message  = null;
		$error    = null;
		$status   = 200;
		try {
			$provider = $this->provider_code( $request );
			try {
				$browser = $this->providers->require_capability( $provider, RepositoryBrowser::class );
			} catch ( UnsupportedProviderCapability ) {
				throw new CredentialRequestException( __( 'A default public repository lookup profile is unavailable for this Git provider.', 'ran-booster' ) );
			}
			if ( true !== $browser->get_public_repository_browse_metadata()?->supports_provider_default_profile ) {
				throw new CredentialRequestException( __( 'A default public repository lookup profile is unavailable for this Git provider.', 'ran-booster' ) );
			}
			if ( ! array_key_exists( 'profile_id', $request ) || ! is_string( $request['profile_id'] ) ) {
				throw new CredentialRequestException( __( 'Choose Anonymous or a saved repository credential.', 'ran-booster' ) );
			}
			$profile_id = wp_unslash( $request['profile_id'] );
			if ( '' !== $profile_id && 1 !== preg_match( '/^[A-Za-z0-9_-]{3,64}$/D', $profile_id ) ) {
				throw new CredentialRequestException( __( 'Choose Anonymous or a saved repository credential.', 'ran-booster' ) );
			}
			if ( '' !== $profile_id ) {
				$profile = $this->secrets->credential_profiles( $provider )[ $profile_id ] ?? null;
				if ( ! is_array( $profile ) || empty( $profile['configured'] ) ) {
					throw new CredentialRequestException( __( 'Choose Anonymous or a saved repository credential.', 'ran-booster' ) );
				}
			}
			$this->branch_check_evidence->bump_provider_generation( $provider->value );

			$this->public_lookup_profiles->set( $provider->value, '' === $profile_id ? null : $profile_id );
			$message = '' === $profile_id
				? __( 'Public repository lookup will use anonymous access.', 'ran-booster' )
				: __( 'Default public repository lookup profile saved.', 'ran-booster' );

			if ( ! $htmx_request ) {
				$this->dashboard->add_message( $message );
			}
		} catch ( \Throwable $exception ) {
			$error  = $this->record_failure( $exception, 'save-public-lookup-profile', 'public_lookup_profile', $this->input_error( $exception ) );
			$status = $exception instanceof CredentialRequestException ? 422 : 500;
		}

		if ( $htmx_request ) {
			if ( $provider instanceof ProviderCode ) {
				$this->respond_to_htmx_public_lookup_profile( $provider->value, $message, $error, $status );
			}
			$this->respond_to_htmx_error(
				$status >= 400 ? $status : 422,
				$error ?? __( 'Booster could not complete the credential request.', 'ran-booster' ),
				'ran-booster-public-lookup-profile-error'
			);
		}
	}
	/**
	 * @param array<string, mixed> $request Untrusted request fields, validated before use.
	 * @param-out string $saved_credential_id
	 */
	private function save_access_profile(
		array $request,
		ProviderCode $provider,
		?string $id,
		string $label,
		?string &$saved_credential_id = null
	): string {
		$kind          = is_string( $request['kind'] ?? null ) ? sanitize_key( wp_unslash( $request['kind'] ) ) : '';
		$admin         = $this->provider_admin( $provider );
		$kind_metadata = $admin->get_credential_kind( $kind );
		if ( null === $kind_metadata ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed translated failure text is escaped by the controller response boundary, not when thrown.
			throw new CredentialRequestException( __( 'Choose a supported credential type.', 'ran-booster' ), field: 'kind' );
		}
		$submitted_configuration = is_array( $request['configuration'] ?? null )
			? wp_unslash( $request['configuration'] )
			: array();
		$configuration           = array();
		foreach ( $kind_metadata->fields as $field ) {
			$value = $submitted_configuration[ $field->key ] ?? '';
			if ( 'url' === $field->type ) {
				$configuration[ $field->key ] = is_string( $value ) ? trim( $value, ' ' ) : '';
			} else {
				$configuration[ $field->key ] = is_string( $value ) ? sanitize_text_field( $value ) : '';
			}
			if ( $field->required && '' === trim( $configuration[ $field->key ] ) ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed translated failure text is escaped by the controller response boundary, not when thrown.
				throw new CredentialRequestException( __( 'Complete every required credential field.', 'ran-booster' ), field: 'configuration.' . $field->key );
			}
			if ( 'email' === $field->type && false === filter_var( $configuration[ $field->key ], FILTER_VALIDATE_EMAIL ) ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed translated failure text is escaped by the controller response boundary, not when thrown.
				throw new CredentialRequestException( __( 'Enter a valid account email address.', 'ran-booster' ), field: 'configuration.' . $field->key );
			}
			if ( 'url' === $field->type && '' !== $configuration[ $field->key ] && ! self::is_valid_credential_url( $configuration[ $field->key ] ) ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed translated failure text is escaped by the controller response boundary, not when thrown.
				throw new CredentialRequestException( __( 'Enter a valid URL.', 'ran-booster' ), field: 'configuration.' . $field->key );
			}
		}
		$secret         = is_string( $request['secret'] ?? null ) ? trim( wp_unslash( $request['secret'] ) ) : '';
		$require_secret = '1' === ( $request['require_secret'] ?? null );
		if ( $require_secret && null === $id ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed translated failure text is escaped by the controller response boundary, not when thrown.
			throw new CredentialRequestException( __( 'Choose a saved repository credential to replace.', 'ran-booster' ) );
		}
		if ( ( null === $id || $require_secret ) && '' === $secret ) {
			$secret_error = $require_secret
				? __( 'Enter a new credential secret to replace the saved one.', 'ran-booster' )
				: __( 'Enter the credential secret.', 'ran-booster' );
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed translated failure text is escaped by the controller response boundary, not when thrown.
			throw new CredentialRequestException( $secret_error, field: 'secret' );
		}
		$manual_expiry_submitted = array_key_exists( 'expires_on', $request );
		$manual_expiry           = null;
		if ( $manual_expiry_submitted ) {
			if ( ! is_string( $request['expires_on'] ) ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed translated failure text is escaped by the controller response boundary, not when thrown.
				throw new CredentialRequestException( __( 'Enter a valid credential expiry date.', 'ran-booster' ), field: 'expires_on' );
			}
			$manual_expiry = trim( wp_unslash( $request['expires_on'] ) );
			$manual_expiry = '' === $manual_expiry ? null : $manual_expiry;
			if ( null !== $manual_expiry
				&& ( 1 !== preg_match( '/\A(\d{4})-(\d{2})-(\d{2})\z/D', $manual_expiry, $expiry_parts )
					|| ! checkdate( (int) $expiry_parts[2], (int) $expiry_parts[3], (int) $expiry_parts[1] ) ) ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed translated failure text is escaped by the controller response boundary, not when thrown.
				throw new CredentialRequestException( __( 'Enter a valid expiry / removal date.', 'ran-booster' ), field: 'expires_on' );
			}
		}
		$existing_manual_expiry = null;
		$provider_expiry        = null;
		if ( null !== $id ) {
			try {

				$observation            = $this->expiry_observations->get( $provider->value, $id );
				$existing_manual_expiry = is_string( $observation['manual_expires_on'] ?? null ) ? $observation['manual_expires_on'] : null;
				$provider_expires_at    = $observation['provider_expires_at'] ?? null;
				$provider_expiry        = is_string( $provider_expires_at ) ? substr( $provider_expires_at, 0, 10 ) : null;
			} catch ( \RuntimeException ) {
				$existing_manual_expiry = null;
				$provider_expiry        = null;
			}
		}
		if ( '' === $secret && null !== $manual_expiry && null !== $provider_expiry && $manual_expiry > $provider_expiry ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed translated failure text is escaped by the controller response boundary, not when thrown.
			throw new CredentialRequestException( __( 'The expiry / removal date cannot be later than the expiry reported by the Git provider.', 'ran-booster' ), field: 'expires_on' );
		}
		$self_destruct = isset( $request['self_destruct'] ) && '1' === $request['self_destruct'];
		if ( $self_destruct && null === $manual_expiry ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed translated failure text is escaped by the controller response boundary, not when thrown.
			throw new CredentialRequestException( __( 'Enter an expiry / removal date before enabling automatic removal.', 'ran-booster' ), field: 'expires_on' );
		}
		$manual_expiry_is_provider_fallback = '' === $secret
			&& null === $existing_manual_expiry
			&& null !== $provider_expiry
			&& $manual_expiry === $provider_expiry;

		$saved_id            = '';
		$message             = $this->updater_lock->run(
			function () use ( $provider, $admin, $kind_metadata, $id, $secret, $require_secret, $label, $kind, $configuration, $self_destruct, $manual_expiry_submitted, $manual_expiry, $manual_expiry_is_provider_fallback, &$saved_id ): string {
				$existing_profile = null === $id ? null : ( $this->secrets->credential_profiles( $provider )[ $id ] ?? null );
				if ( $require_secret && ( ! is_array( $existing_profile ) || ! empty( $existing_profile['immutable'] ) || 'file' !== ( $existing_profile['source'] ?? null ) ) ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed translated failure text is escaped by the controller response boundary, not when thrown.
					throw new CredentialRequestException( __( 'That repository credential is no longer available to replace. Reload the page and choose a saved credential.', 'ran-booster' ) );
				}
				if ( is_array( $existing_profile ) && ( $existing_profile['kind'] ?? null ) === $kind ) {
					$existing_config = is_array( $existing_profile['configuration'] ?? null ) ? $existing_profile['configuration'] : array();
					foreach ( $kind_metadata->fields as $field ) {
						if ( $field->host_determining
							&& ! $field->required
							&& '' === ( $configuration[ $field->key ] ?? '' )
							&& ! array_key_exists( $field->key, $existing_config ) ) {
							unset( $configuration[ $field->key ] );
						}
					}
				}
				if ( '' === $secret && is_array( $existing_profile ) && $this->host_determining_fields_changed( $admin, $existing_profile, $kind, $configuration ) ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed translated failure text is escaped by the controller response boundary, not when thrown.
					throw new CredentialRequestException( __( 'Enter the credential secret again when changing a host setting.', 'ran-booster' ), field: 'secret' );
				}
				$is_replacement = is_array( $existing_profile ) && '' !== $secret;
				$access_changed = is_array( $existing_profile )
					&& ( $is_replacement
						|| ( $existing_profile['kind'] ?? null ) !== $kind
						|| ! is_array( $existing_profile['configuration'] ?? null )
						|| $configuration !== $existing_profile['configuration'] );
				if ( $access_changed && null !== $id ) {
					$this->branch_check_evidence->bump_profile_generation( $provider->value, $id );
				}
				$save_once       = fn (): string => $this->secrets->save_credential(
					$provider,
					$id,
					array(
						'label'         => $label,
						'kind'          => $kind,
						'configuration' => $configuration,
						'self_destruct' => $self_destruct,
						'destroy_on'    => $self_destruct ? $manual_expiry : null,
					),
					$secret,
					true,
					$require_secret
				);
				$storage_created = false;
				try {
					$saved_id = $save_once();
				} catch ( SecretsStorageUnavailable $failure ) {
					if ( SecretsStorageUnavailable::REASON_PATH_NOT_CONFIGURED !== $failure->reason() ) {
						throw $failure;
					}
					$this->bootstrap_storage_for_save();
					$saved_id        = $save_once();
					$storage_created = true;
				}
				$saved_profile = $this->secrets->credential_profiles( $provider )[ $saved_id ] ?? null;
				if ( ! is_array( $saved_profile )
					|| ( $saved_profile['label'] ?? null ) !== $label
					|| ( $saved_profile['kind'] ?? null ) !== $kind
					|| ! is_array( $saved_profile['configuration'] ?? null )
					|| array() !== array_diff_assoc( $configuration, $saved_profile['configuration'] )
					|| ( $saved_profile['self_destruct'] ?? null ) !== $self_destruct
					|| ( $self_destruct ? $manual_expiry : null ) !== ( $saved_profile['destroy_on'] ?? null )
					|| empty( $saved_profile['configured'] ) ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed translated failure text is escaped by the controller response boundary, not when thrown.
					throw new CredentialRequestException( __( 'Booster could not verify that the repository credential was saved.', 'ran-booster' ) );
				}
				if ( $is_replacement ) {

					$this->expiry_observations->reset_for_replacement( $provider->value, $saved_id );
				}
				if ( $manual_expiry_submitted && ! $manual_expiry_is_provider_fallback ) {

					$this->expiry_observations->set_manual_expiry( $provider->value, $saved_id, $manual_expiry );
				}
				$base_message = $self_destruct
						? __( 'Repository credential saved with automatic removal enabled.', 'ran-booster' )
					: ( $is_replacement
							? __( 'Repository credential replaced.', 'ran-booster' )
							: __( 'Repository credential saved.', 'ran-booster' ) );
				return $storage_created
					? __( 'Encrypted storage created.', 'ran-booster' ) . ' ' . $base_message
					: $base_message;
			},
			owner_operation: 'credential_save'
		);
		$saved_credential_id = $saved_id;
		// The check runs after the save has written and released its locks, so a slow provider cannot hold or undo it.
		return '' === $secret ? $message : $this->with_check_result( $message, $provider, $saved_id );
	}

	/**
	 * Check whether editing a saved credential changes any host-determining configuration field.
	 *
	 * @param array<string, mixed>  $existing_profile
	 * @param array<string, string> $configuration
	 */
	private function host_determining_fields_changed(
		ProviderAdminMetadata $admin,
		array $existing_profile,
		string $kind,
		array $configuration
	): bool {
		$existing_kind   = is_string( $existing_profile['kind'] ?? null ) ? $existing_profile['kind'] : '';
		$existing_config = is_array( $existing_profile['configuration'] ?? null ) ? $existing_profile['configuration'] : array();
		$existing_keys   = $this->host_determining_field_keys( $admin, $existing_kind );
		$next_keys       = $this->host_determining_field_keys( $admin, $kind );
		if ( null === $existing_keys || null === $next_keys ) {
			return $existing_kind !== $kind || $existing_config !== $configuration;
		}
		if ( $existing_keys !== $next_keys ) {
			return true;
		}
		if ( $existing_kind !== $kind && array() !== $next_keys ) {
			return true;
		}
		foreach ( $next_keys as $key ) {
			$had_key = array_key_exists( $key, $existing_config );
			$has_key = array_key_exists( $key, $configuration );
			if ( $had_key !== $has_key ) {
				return true;
			}
			if ( $had_key && ( ! is_string( $existing_config[ $key ] ) || $configuration[ $key ] !== $existing_config[ $key ] ) ) {
				return true;
			}
		}

		return false;
	}

	/** @return list<string>|null */
	private function host_determining_field_keys( ProviderAdminMetadata $admin, string $kind_code ): ?array {
		$kind = $admin->get_credential_kind( $kind_code );
		if ( null === $kind ) {
			return null;
		}
		$keys = array();
		foreach ( $kind->fields as $field ) {
			if ( $field->host_determining ) {
				$keys[] = $field->key;
			}
		}
		sort( $keys, SORT_STRING );

		return $keys;
	}
	/**
	 * @param array<string, mixed> $request Untrusted request fields, validated before use.
	 * @param-out ?string $rotated_webhook
	 */
	private function save_webhook_profile(
		array $request,
		ProviderCode $provider,
		?string $id,
		string $label,
		?string &$rotated_webhook = null
	): string {
		$admin          = $this->provider_admin( $provider );
		$normalizer     = $this->providers->require_capability( $provider, WebhookNormalizer::class );
		$scope          = is_string( $request['scope'] ?? null ) ? sanitize_key( wp_unslash( $request['scope'] ) ) : '';
		$target         = is_string( $request['target'] ?? null ) ? sanitize_text_field( wp_unslash( $request['target'] ) ) : '';
		$secret         = is_string( $request['secret'] ?? null ) ? trim( wp_unslash( $request['secret'] ) ) : '';
		$scope_metadata = $admin->get_webhook_scope( $scope );
		if ( null === $scope_metadata ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed translated failure text is escaped by the controller response boundary, not when thrown.
			throw new CredentialRequestException( __( 'Choose a supported webhook secret scope.', 'ran-booster' ), field: 'scope' );
		}

		if ( $scope_metadata->requires_target && '' === trim( $target ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed translated failure text is escaped by the controller response boundary, not when thrown.
			throw new CredentialRequestException( __( 'Enter the target for this webhook secret scope.', 'ran-booster' ), field: 'target' );
		}
		if ( null === $id && '' === $secret ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed translated failure text is escaped by the controller response boundary, not when thrown.
			throw new CredentialRequestException( __( 'Enter the webhook secret.', 'ran-booster' ), field: 'secret' );
		}
		if ( '' !== $secret && ( strlen( $secret ) < 32 || strlen( $secret ) > 512 || 1 === preg_match( '/[\x00-\x1F\x7F]/', $secret ) ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed translated failure text is escaped by the controller response boundary, not when thrown.
			throw new CredentialRequestException( __( 'Enter a webhook secret containing 32 to 512 bytes without control characters.', 'ran-booster' ), field: 'secret' );
		}
		$authority_id = '';
		try {
			if ( 'repository' === $scope ) {
				$authority_id = $this->webhook_authorities->resolve( $provider, $normalizer->get_webhook_policy(), $target );
			} elseif ( 'owner' === $scope && $scope_metadata->requires_managed_target ) {
				$target = $this->webhook_authorities->resolve_owner( $provider, $target );
			}
		} catch ( CredentialRequestException $failure ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed translated failure text is escaped by the controller response boundary, not when thrown.
			throw new CredentialRequestException( $failure->getMessage(), $failure->getCode(), $failure, $failure->field ?? 'target' );
		}
		$value_changed   = false;
		$storage_created = false;
		$save_webhook    = function () use ( $provider, $id, $label, $scope, $target, $authority_id, $secret, &$value_changed ): string {
			return $this->secrets->save_webhook(
				$provider,
				$id,
				array(
					'label'        => $label,
					'scope'        => $scope,
					'target'       => $target,
					'authority_id' => $authority_id,
					'origin'       => 'manual',
				),
				$secret,
				$value_changed
			);
		};
		try {
			try {
				$saved_id = $save_webhook();
			} catch ( SecretsStorageUnavailable $failure ) {
				if ( SecretsStorageUnavailable::REASON_PATH_NOT_CONFIGURED !== $failure->reason() ) {
					throw $failure;
				}
				$this->bootstrap_storage_for_save();
				$saved_id        = $save_webhook();
				$storage_created = true;
			}
		} catch ( InvalidWebhookInput $failure ) {
			if ( InvalidWebhookInput::CAPACITY !== $failure->reason ) {
				throw $failure;
			}
			$advice = null === $admin->get_webhook_scope( 'owner' )
				? __( 'Remove a secret before adding another.', 'ran-booster' )
				: __( 'Use one shared owner secret for several repositories, or remove a secret before adding another.', 'ran-booster' );
			/* translators: %d: the Git provider's webhook-secret limit. */
			$message = sprintf( __( 'This Git provider already has its limit of %d webhook secrets.', 'ran-booster' ), $failure->limit ?? \RAN\Secrets\SecretsFile::webhook_profile_limit() ) . ' ' . $advice;
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed translated failure text is escaped by the controller response boundary, not when thrown.
			throw new CredentialRequestException( $message, 0, $failure );
		}
		$saved_profile = $this->secrets->webhook_profiles( $provider )[ $saved_id ] ?? null;
		if ( ! is_array( $saved_profile )
			|| ( $saved_profile['label'] ?? null ) !== $label
			|| ( $saved_profile['scope'] ?? null ) !== $scope
			|| ( $saved_profile['target'] ?? null ) !== $target
			|| ( $saved_profile['authority_id'] ?? null ) !== $authority_id
			|| 'manual' !== ( $saved_profile['origin'] ?? null )
			|| empty( $saved_profile['configured'] ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed translated failure text is escaped by the controller response boundary, not when thrown.
			throw new CredentialRequestException( __( 'Booster could not verify that the webhook secret was saved.', 'ran-booster' ) );
		}
		$rotated_webhook = $value_changed ? $saved_id : null;
		return $storage_created
			? __( 'Encrypted storage created.', 'ran-booster' ) . ' ' . __( 'Webhook secret saved.', 'ran-booster' )
			: __( 'Webhook secret saved.', 'ran-booster' );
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

		return is_string( $id ) && is_string( $nonce ) && 1 === preg_match( '/\A[A-Za-z0-9_-]{3,64}\z/D', $id )
			&& false !== wp_verify_nonce( $nonce, 'ran-booster-rotated-secret|' . $provider . '|' . $id )
				? self::rotation_args( $provider, $id, $nonce )
				: array();
	}
	private function require_delete_confirmation( ProviderCode $provider, string $kind, ?string $id ): void {
		$is_webhook = 'delete-webhook-secret' === $kind;
		if ( null === $id ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed translated failure text is escaped by the controller response boundary, not when thrown.
			throw new CredentialRequestException( $is_webhook ? __( 'Choose a webhook secret to remove.', 'ran-booster' ) : __( 'Choose a repository credential to remove.', 'ran-booster' ) );
		}
		$profiles = $is_webhook ? $this->secrets->webhook_profiles( $provider ) : $this->secrets->credential_profiles( $provider );
		$profile  = $profiles[ $id ] ?? null;
		if ( ! is_array( $profile ) || ! empty( $profile['immutable'] ) || 'file' !== ( $profile['source'] ?? null ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed translated failure text is escaped by the controller response boundary, not when thrown.
			throw new CredentialRequestException( $is_webhook ? __( 'Choose a saved webhook secret to remove.', 'ran-booster' ) : __( 'Choose a saved repository credential to remove.', 'ran-booster' ) );
		}
		if ( $this->is_htmx_request() ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed translated failure text is escaped by the controller response boundary, not when thrown.
			throw new CredentialRequestException( __( 'Confirm this deletion before continuing.', 'ran-booster' ) );
		}
		self::$pending_confirm[ $provider->value ] = array(
			'kind' => $kind,
			'id'   => $id,
		);
	}

	private function require_swap_confirmation( ProviderCode $provider, ?string $id ): void {
		if ( null === $id ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed translated failure text is escaped by the controller response boundary, not when thrown.
			throw new CredentialRequestException( __( 'Choose a repository credential to swap.', 'ran-booster' ) );
		}
		$profile = $this->secrets->credential_profiles( $provider )[ $id ] ?? null;
		if ( ! is_array( $profile ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed translated failure text is escaped by the controller response boundary, not when thrown.
			throw new CredentialRequestException( __( 'Choose a saved repository credential to swap.', 'ran-booster' ) );
		}
		if ( $this->is_htmx_request() ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed translated failure text is escaped by the controller response boundary, not when thrown.
			throw new CredentialRequestException( __( 'Confirm this credential swap before continuing.', 'ran-booster' ) );
		}
		self::$pending_confirm[ $provider->value ] = array(
			'kind' => 'swap-credential',
			'id'   => $id,
		);
	}

	/**
	 * Swap connected packages (and optionally the default public-lookup slot) to another credential without deleting the source.
	 */
	private function swap_access_profile(
		ProviderCode $provider,
		?string $id,
		?string $replacement_id = null,
		bool $transfer_public_lookup = false
	): string {
		if ( null === $id ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed translated failure text is escaped by the controller response boundary, not when thrown.
			throw new CredentialRequestException( __( 'Choose a repository credential to swap.', 'ran-booster' ) );
		}

		return $this->updater_lock->run(
			function () use ( $provider, $id, $replacement_id, $transfer_public_lookup ): string {
				$profiles = $this->secrets->credential_profiles( $provider );
				$profile  = $profiles[ $id ] ?? null;
				if ( ! is_array( $profile ) ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed translated failure text is escaped by the controller response boundary, not when thrown.
					throw new CredentialRequestException( __( 'Choose a saved repository credential to swap.', 'ran-booster' ) );
				}

				$usage_count         = $this->credential_usage->read( $provider, $id )['total'];
				$holds_public_lookup = $id === $this->public_lookup_profiles->get_fresh( $provider->value );
				if ( 0 === $usage_count && ! $holds_public_lookup ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed translated failure text is escaped by the controller response boundary, not when thrown.
					throw new CredentialRequestException( __( 'This repository credential has no connected packages or default public lookup assignment to swap.', 'ran-booster' ) );
				}
				if ( null === $replacement_id ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed translated failure text is escaped by the controller response boundary, not when thrown.
					throw new CredentialRequestException( __( 'Choose a replacement credential before swapping.', 'ran-booster' ), field: 'replacement_id' );
				}
				if ( self::DEFAULT_PUBLIC_REPLACEMENT === $replacement_id ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed translated failure text is escaped by the controller response boundary, not when thrown.
					throw new CredentialRequestException( __( 'Choose a different saved repository credential as the replacement.', 'ran-booster' ), field: 'replacement_id' );
				}
				$replacement_label = $this->require_replacement_credential_label( $profiles, $id, $replacement_id );
				if ( 0 === $usage_count && $holds_public_lookup && ! $transfer_public_lookup ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed translated failure text is escaped by the controller response boundary, not when thrown.
					throw new CredentialRequestException( __( 'Transfer default public repository lookup to switch this credential.', 'ran-booster' ), field: 'transfer_public_lookup' );
				}

				$reassigned_count = $usage_count > 0
					? $this->credential_usage->reassign( $provider, $id, $replacement_id )
					: 0;
				$lookup_outcome   = $this->transition_public_lookup_default(
					$provider,
					$id,
					$replacement_id,
					$holds_public_lookup && $transfer_public_lookup,
					'swap-access-profile'
				);

				if ( $reassigned_count > 0 || 'transferred' === $lookup_outcome ) {
					BoosterLogger::log(
						sprintf( 'Swapped %d managed packages to another credential.', $reassigned_count ),
						array(
							'source'       => 'admin',
							'operation'    => 'credential_profile',
							'step'         => 'credential_swap',
							'provider'     => $provider->value,
							'outcome_code' => 'credential',
						)
					);
					$this->invalidate_branch_evidence(
						$provider,
						'swap-access-profile',
						'repository branch evidence invalidation failed after credential swap',
						$reassigned_count > 0 ? $id : null
					);
				}

				if ( $reassigned_count > 0 ) {
					$message = sprintf(
						/* translators: 1: number of connected packages reassigned, 2: replacement credential label. */
						_n( '%1$d connected package now uses %2$s. The previous credential was kept.', '%1$d connected packages now use %2$s. The previous credential was kept.', $reassigned_count, 'ran-booster' ),
						$reassigned_count,
						$replacement_label
					);
					$suffix = $this->public_lookup_outcome_suffix( $lookup_outcome, $replacement_label );
					if ( '' !== $suffix ) {
						$message .= ' ' . $suffix;
					}

					return $this->bounded_interaction_error( $message, false );
				}

				if ( 'transferred' === $lookup_outcome ) {
					return $this->bounded_interaction_error(
						sprintf(
							/* translators: %s: replacement credential label. */
							__( 'Public repository lookup now uses %s. The previous credential was kept.', 'ran-booster' ),
							$replacement_label
						),
						false
					);
				}
				if ( 'skipped' === $lookup_outcome ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed translated failure text is escaped by the controller response boundary, not when thrown.
					throw new CredentialRequestException( __( 'The default public repository lookup credential changed before this swap completed. Reload the page and verify the current setting.', 'ran-booster' ) );
				}
				if ( 'failed' === $lookup_outcome ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed translated failure text is escaped by the controller response boundary, not when thrown.
					throw new CredentialRequestException( __( 'Booster could not update the default public repository lookup credential. The previous credential was kept.', 'ran-booster' ) );
				}

				return __( 'No connected packages needed to be swapped. The previous credential was kept.', 'ran-booster' );
			},
			owner_operation: 'credential_swap'
		);
	}

	/**
	 * Validate that a chosen replacement credential exists, differs from the source, and is configured.
	 *
	 * @param array<string, array<string, mixed>> $profiles Provider credential profiles keyed by ID.
	 */
	private function require_replacement_credential_label( array $profiles, string $source_id, string $replacement_id ): string {
		if ( $replacement_id === $source_id ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed translated failure text is escaped by the controller response boundary, not when thrown.
			throw new CredentialRequestException( __( 'Choose a different saved repository credential as the replacement.', 'ran-booster' ), field: 'replacement_id' );
		}
		$replacement_profile = $profiles[ $replacement_id ] ?? null;
		if ( ! is_array( $replacement_profile ) || empty( $replacement_profile['configured'] ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed translated failure text is escaped by the controller response boundary, not when thrown.
			throw new CredentialRequestException( __( 'The chosen replacement credential is no longer available. Choose another replacement.', 'ran-booster' ), field: 'replacement_id' );
		}

		return is_string( $replacement_profile['label'] ?? null ) && '' !== trim( $replacement_profile['label'] )
			? $replacement_profile['label']
			: $replacement_id;
	}

	/**
	 * Atomically update or clear the provider default public-lookup slot when still owned by $source_id.
	 *
	 * @return 'unchanged'|'transferred'|'cleared'|'skipped'|'failed'
	 */
	private function transition_public_lookup_default(
		ProviderCode $provider,
		string $source_id,
		?string $target_id,
		bool $should_update,
		string $operation
	): string {
		if ( ! $should_update ) {
			return 'unchanged';
		}
		try {
			$applied = $this->public_lookup_profiles->set_if_current( $provider->value, $target_id, $source_id );
		} catch ( \Throwable $failure ) {
			BoosterLogger::log_exception(
				'default public lookup profile update failed after credential mutation',
				$failure,
				array(
					'source'    => 'admin',
					'operation' => $operation,
					'step'      => 'public_lookup_profile_update',
					'provider'  => $provider->value,
				)
			);

			return 'failed';
		}
		if ( ! $applied ) {
			return 'skipped';
		}

		return null === $target_id ? 'cleared' : 'transferred';
	}

	/**
	 * Format the user-facing suffix describing a default public-lookup CAS outcome after a committed mutation.
	 *
	 * @param 'unchanged'|'transferred'|'cleared'|'skipped'|'failed' $outcome
	 */
	private function public_lookup_outcome_suffix( string $outcome, string $replacement_label ): string {
		return match ( $outcome ) {
			'transferred' => sprintf(
				/* translators: %s: replacement credential label. */
				__( 'Public repository lookup now uses %s.', 'ran-booster' ),
				$replacement_label
			),
			'cleared'     => __( 'Public repository lookup now uses anonymous access.', 'ran-booster' ),
			'skipped'     => __( 'Default public repository lookup had already changed in another request and was left unchanged.', 'ran-booster' ),
			'failed'      => __( 'Default public repository lookup could not be updated and must be checked separately.', 'ran-booster' ),
			default       => '',
		};
	}

	private function invalidate_branch_evidence(
		ProviderCode $provider,
		string $operation,
		string $failure_message,
		?string $profile_id = null
	): void {
		try {
			if ( null !== $profile_id ) {
				$this->branch_check_evidence->bump_profile_generation( $provider->value, $profile_id );
			} else {
				$this->branch_check_evidence->bump_provider_generation( $provider->value );
			}
		} catch ( \Throwable $failure ) {
			BoosterLogger::log_exception(
				$failure_message,
				$failure,
				array(
					'source'    => 'admin',
					'operation' => $operation,
					'step'      => 'branch_check_evidence_invalidation',
					'provider'  => $provider->value,
				)
			);
		}
	}

	private function delete_access_profile(
		ProviderCode $provider,
		?string $id,
		?string $replacement_id = null,
		bool $transfer_public_lookup = false
	): string {
		if ( null === $id ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed translated failure text is escaped by the controller response boundary, not when thrown.
			throw new CredentialRequestException( __( 'Choose a repository credential to remove.', 'ran-booster' ) );
		}

		return $this->updater_lock->run(
			function () use ( $provider, $id, $replacement_id, $transfer_public_lookup ): string {
				$profiles = $this->secrets->credential_profiles( $provider );
				$profile  = $profiles[ $id ] ?? null;
				if ( ! is_array( $profile ) || ! empty( $profile['immutable'] ) || 'file' !== ( $profile['source'] ?? null ) ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed translated failure text is escaped by the controller response boundary, not when thrown.
					throw new CredentialRequestException( __( 'Choose a saved repository credential to remove.', 'ran-booster' ) );
				}

				$usage_count         = $this->credential_usage->read( $provider, $id )['total'];
				$holds_public_lookup = $id === $this->public_lookup_profiles->get_fresh( $provider->value );
				$reassigned_count    = 0;
				$reassigned_public   = false;
				$replacement_label   = '';
				$transfer_target_id  = null;
				if ( $usage_count > 0 ) {
					if ( null === $replacement_id ) {
						throw new CredentialRequestException(
							sprintf(
								/* translators: %d is the number of managed packages using this repository credential. */
								_n( 'This repository credential is used by %d managed package. Choose a replacement before deleting it.', 'This repository credential is used by %d managed packages. Choose a replacement before deleting it.', $usage_count, 'ran-booster' ), // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed translated failure text is escaped by the controller response boundary, not when thrown.
								$usage_count // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal count is escaped at the response boundary.
							),
							field: 'replacement_id'
						);
					}
					if ( self::DEFAULT_PUBLIC_REPLACEMENT === $replacement_id ) {
						$this->secrets->assert_managed_storage_ready();
						$reassigned_count  = $this->credential_usage->reassign( $provider, $id, null );
						$reassigned_public = true;
					} else {
						$replacement_label = $this->require_replacement_credential_label( $profiles, $id, $replacement_id );
						$this->secrets->assert_managed_storage_ready();
						$reassigned_count = $this->credential_usage->reassign( $provider, $id, $replacement_id );
					}
					if ( $reassigned_count > 0 ) {
						BoosterLogger::log(
							sprintf( 'Reassigned %d managed packages before credential removal.', $reassigned_count ),
							array(
								'source'       => 'admin',
								'operation'    => 'credential_profile',
								'step'         => 'credential_reassignment',
								'provider'     => $provider->value,
								'outcome_code' => $reassigned_public ? 'default_public' : 'credential',
							)
						);
					}
				}
				if ( $holds_public_lookup && $transfer_public_lookup && null !== $replacement_id && self::DEFAULT_PUBLIC_REPLACEMENT !== $replacement_id ) {
					if ( '' === $replacement_label ) {
						$replacement_label = $this->require_replacement_credential_label( $profiles, $id, $replacement_id );
					}
					$transfer_target_id = $replacement_id;
				}

				if ( ! $this->secrets->delete_credential( $provider, $id ) || isset( $this->secrets->credential_profiles( $provider )[ $id ] ) ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed translated failure text is escaped by the controller response boundary, not when thrown.
					throw new CredentialRequestException( __( 'Booster could not verify that the repository credential was removed.', 'ran-booster' ) );
				}
				$lookup_outcome = $this->transition_public_lookup_default(
					$provider,
					$id,
					$transfer_target_id,
					$holds_public_lookup,
					'delete-access-profile'
				);

				$this->expiry_observations->reset_for_replacement( $provider->value, $id );
				$this->invalidate_branch_evidence(
					$provider,
					'delete-access-profile',
					'repository branch evidence invalidation failed after credential removal',
					$id
				);
				$lookup_suffix = $this->public_lookup_outcome_suffix( $lookup_outcome, $replacement_label );
				if ( $reassigned_count > 0 ) {
					$message = $reassigned_public
						? sprintf(
							/* translators: %d is the number of connected packages switched to default or public access. */
							_n( 'Repository credential removed. %d connected package now uses default or public access.', 'Repository credential removed. %d connected packages now use default or public access.', $reassigned_count, 'ran-booster' ),
							$reassigned_count
						)
						: sprintf(
							/* translators: 1: number of connected packages reassigned, 2: replacement credential label. */
							_n( 'Repository credential removed. %1$d connected package now uses %2$s.', 'Repository credential removed. %1$d connected packages now use %2$s.', $reassigned_count, 'ran-booster' ),
							$reassigned_count,
							$replacement_label
						);
					if ( '' !== $lookup_suffix ) {
						$message .= ' ' . $lookup_suffix;
					}

					return $this->bounded_interaction_error( $message, false );
				}
				if ( '' !== $lookup_suffix ) {
					return $this->bounded_interaction_error(
						__( 'Repository credential removed.', 'ran-booster' ) . ' ' . $lookup_suffix,
						false
					);
				}

				return __( 'Repository credential removed.', 'ran-booster' );
			},
			owner_operation: 'credential_delete'
		);
	}
	private function delete_webhook_profile( ProviderCode $provider, ?string $id ): string {
		if ( null === $id ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed translated failure text is escaped by the controller response boundary, not when thrown.
			throw new CredentialRequestException( __( 'Choose a webhook secret to remove.', 'ran-booster' ) );
		}
		$profile = $this->secrets->webhook_profiles( $provider )[ $id ] ?? null;
		if ( ! is_array( $profile ) || ! empty( $profile['immutable'] ) || 'file' !== ( $profile['source'] ?? null ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed translated failure text is escaped by the controller response boundary, not when thrown.
			throw new CredentialRequestException( __( 'Choose a saved webhook secret to remove.', 'ran-booster' ) );
		}
		if ( ! $this->secrets->delete_webhook( $provider, $id ) || isset( $this->secrets->webhook_profiles( $provider )[ $id ] ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed translated failure text is escaped by the controller response boundary, not when thrown.
			throw new CredentialRequestException( __( 'Booster could not verify that the webhook secret was removed.', 'ran-booster' ) );
		}
		return __( 'Webhook secret removed.', 'ran-booster' );
	}
	/**
	 * Using, validating or changing a credential needs the same secret authority as the storage actions.
	 *
	 * @param string                         $nonce           Expected nonce action.
	 * @param string|null                    $error_region_id Explicit error-region element id to retarget on HTMX expiry.
	 * @param (callable(string): never)|null $on_expired      Optional custom HTMX expired-session responder.
	 */
	private function authorize( string $nonce, ?string $error_region_id = null, ?callable $on_expired = null ): void {
		$request_method = $_SERVER['REQUEST_METHOD'] ?? null;
		if ( ! is_string( $request_method ) || 'POST' !== strtoupper( $request_method ) ) {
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
			$on_expired ?? fn ( string $message ): never => $this->respond_to_htmx_error( 422, $message, $error_region_id )
		);
		check_admin_referer( $nonce );
	}

	/** @param array<string, mixed> $request Untrusted request fields. */
	private function validation_error_credential_id( array $request ): ?string {
		$target = $_SERVER['HTTP_HX_TARGET'] ?? null;
		if ( is_string( $target ) && 1 === preg_match( '/\Aran-booster-credential-validation-error-([A-Za-z0-9_-]{3,64})\z/D', trim( $target ), $matches ) ) {
			return $matches[1];
		}
		$raw = $request['id'] ?? null;
		if ( is_string( $raw ) ) {
			$trimmed = trim( wp_unslash( $raw ) );
			if ( 1 === preg_match( '/\A[A-Za-z0-9_-]{3,64}\z/D', $trimmed ) ) {
				return $trimmed;
			}
		}

		return null;
	}
	/** @param array<string, mixed> $request Untrusted request fields, validated before use. */
	private function profile_id( array $request ): ?string {
		if ( ! array_key_exists( 'id', $request ) ) {
			return null;
		}
		if ( ! is_string( $request['id'] ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed translated failure text is escaped by the controller response boundary, not when thrown.
			throw new CredentialRequestException( __( 'Choose a valid credential profile.', 'ran-booster' ) );
		}
		$id = trim( wp_unslash( $request['id'] ) );
		if ( '' !== $id && 1 !== preg_match( '/^[A-Za-z0-9_-]{3,64}$/D', $id ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed translated failure text is escaped by the controller response boundary, not when thrown.
			throw new CredentialRequestException( __( 'Choose a valid credential profile.', 'ran-booster' ) );
		}
		return '' === $id ? null : $id;
	}
	/** @param array<string, mixed> $request Untrusted request fields, validated before use. */
	private function replacement_profile_id( array $request ): ?string {
		if ( ! array_key_exists( 'replacement_id', $request ) ) {
			return null;
		}
		if ( ! is_string( $request['replacement_id'] ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed translated failure text is escaped by the controller response boundary, not when thrown.
			throw new CredentialRequestException( __( 'Choose a valid replacement.', 'ran-booster' ), field: 'replacement_id' );
		}
		$replacement_id = trim( wp_unslash( $request['replacement_id'] ) );
		if ( '' === $replacement_id ) {
			return null;
		}
		if ( self::DEFAULT_PUBLIC_REPLACEMENT === $replacement_id ) {
			return self::DEFAULT_PUBLIC_REPLACEMENT;
		}
		if ( 1 !== preg_match( '/^[A-Za-z0-9_-]{3,64}$/D', $replacement_id ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed translated failure text is escaped by the controller response boundary, not when thrown.
			throw new CredentialRequestException( __( 'Choose a valid replacement.', 'ran-booster' ), field: 'replacement_id' );
		}

		return $replacement_id;
	}

	private function bootstrap_storage_for_save(): void {
		$provisioner = $this->secrets_storage ?? new SecretsStorageProvisioner( secrets: $this->secrets );
		try {
			$status = $provisioner->status();
		} catch ( \Throwable $failure ) {
			BoosterLogger::log_exception(
				'secrets storage setup status check failed',
				$failure,
				array(
					'operation'    => 'credential_profile',
					'outcome_code' => 'storage_status_failed',
					'step'         => 'storage_setup',
				)
			);
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed translated failure text is escaped by the controller response boundary, not when thrown.
			throw new CredentialRequestException( $this->storage_setup_failure_message( 'storage_status_failed' ), 0, $failure );
		}
		if ( ! $status->can_provision_automatically() ) {
			BoosterLogger::log(
				'Credential storage setup refused.',
				array(
					'operation'    => 'credential_profile',
					'outcome_code' => $status->code(),
					'step'         => 'storage_setup',
				)
			);
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed translated failure text is escaped by the controller response boundary, not when thrown.
			throw new CredentialRequestException( $this->storage_setup_failure_message( $status->code() ) );
		}
		try {
			$result = $provisioner->provision();
		} catch ( \Throwable $failure ) {
			BoosterLogger::log_exception(
				'secrets storage setup failed',
				$failure,
				array(
					'operation'    => 'credential_profile',
					'outcome_code' => 'provisioning_failed',
					'step'         => 'storage_setup',
				)
			);
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed translated failure text is escaped by the controller response boundary, not when thrown.
			throw new CredentialRequestException( $this->storage_setup_failure_message( 'provisioning_failed' ), 0, $failure );
		}
		$candidate = $result->candidate_path();
		if ( ! $result->requires_next_request_verification() || ! is_string( $candidate ) || '' === $candidate ) {
			BoosterLogger::log(
				'Credential storage setup did not complete.',
				array(
					'operation'    => 'credential_profile',
					'outcome_code' => $result->code(),
					'step'         => 'storage_setup',
				)
			);
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed translated failure text is escaped by the controller response boundary, not when thrown.
			throw new CredentialRequestException( $this->storage_setup_failure_message( $result->code() ) );
		}
		$this->secrets->bind_provisioned_path( $candidate );
	}

	private function storage_setup_failure_message( string $code ): string {
		$wp_config_write_codes = array(
			'wp_config_not_writable',
			'config_directory_invalid',
			'config_file_invalid',
			'config_owner_invalid',
			'config_permissions_unsafe',
			'lock_open_failed',
			'lock_permissions_failed',
			'lock_failed',
			'temporary_create_failed',
			'temporary_write_failed',
			'temporary_permissions_failed',
			'temporary_ownership_failed',
			'temporary_flush_failed',
			'temporary_sync_failed',
			'replace_failed',
			'wp_config_write_failed',
		);
		if ( in_array( $code, $wp_config_write_codes, true ) ) {
			/* translators: Keep under 255 bytes (signed interaction notice cap). */
			return __( 'Nothing was saved. wp-config.php is not writable, so Booster cannot set up encrypted storage automatically. Open Secure credential storage in Settings for manual setup instructions.', 'ran-booster' );
		}
		if ( 'wp_config_unavailable' === $code ) {
			/* translators: Keep under 255 bytes (signed interaction notice cap). */
			return __( 'Nothing was saved. Booster could not safely identify wp-config.php, so it cannot set up encrypted storage automatically. Open Secure credential storage in Settings for manual setup instructions.', 'ran-booster' );
		}

		/* translators: Keep under 255 bytes (signed interaction notice cap). */
		return __( 'Nothing was saved. Booster could not set up encrypted storage automatically. Open Secure credential storage in Settings for manual setup instructions.', 'ran-booster' );
	}

	/**
	 * Build an allowlisted return URL back to Install Plugin or Install Theme after saving a credential (#891).
	 *
	 * @param array<string, mixed> $request
	 */
	private function install_return_url( array $request, ProviderCode $provider, string $saved_credential_id ): ?string {
		$return_page = is_string( $request['return_page'] ?? null ) ? sanitize_key( wp_unslash( $request['return_page'] ) ) : '';
		if ( ! in_array( $return_page, array( 'ran-booster-plugins-create', 'ran-booster-themes-create' ), true ) ) {
			return null;
		}
		if ( 1 !== preg_match( '/\A[A-Za-z0-9_-]{3,64}\z/D', $saved_credential_id ) ) {
			return null;
		}
		$is_replace = is_string( $request['id'] ?? null ) && '' !== trim( wp_unslash( $request['id'] ) );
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
		$return_repository = is_string( $request['return_repository'] ?? null ) ? trim( wp_unslash( $request['return_repository'] ) ) : '';
		if ( '' !== $return_repository && PackageConnectionEligibility::is_supported_repository( $return_repository ) ) {
			$args['return_repository'] = $return_repository;
		}
		$return_target_type = 'ran-booster-themes-create' === $return_page ? 'theme' : 'plugin';
		$return_relink      = is_string( $request['return_relink'] ?? null ) ? wp_unslash( $request['return_relink'] ) : '';
		$return_connect     = is_string( $request['return_connect'] ?? null ) ? wp_unslash( $request['return_connect'] ) : '';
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
		if ( $this->is_htmx_request() ) {
			$this->emit_htmx_status( 200 );
			$this->emit_success_header( $message );
			$this->emit_htmx_header( 'HX-Redirect', $return_url );
			$this->terminate_htmx_response();
		}
		wp_safe_redirect( $return_url );
		$this->terminate_htmx_response();
	}

	private function complete_mutation( string $message, ?SignedAdminInteractionRequest $request ): void {
		if ( null === $request || null === $this->interaction ) {
			$this->dashboard->add_message( $message );
			return;
		}
		// The signed interaction response ends the request inside the dispatcher's hold, so held Activity listeners run first.
		\RAN\Activity\ActivityStore::announce_held();
		$this->interaction->respond_to_provider_profile_success( $request, $message );
	}
	/** @param array<string, mixed> $submitted_request Untrusted request fields, sanitized before capture. */
	private function profile_failure(
		string $action,
		?SignedAdminInteractionRequest $request,
		\Throwable $exception,
		?ProviderCode $provider = null,
		?string $id = null,
		array $submitted_request = array()
	): void {
		$storage_unavailable = $exception instanceof SecretsStorageUnavailable;
		$actionable_error    = $storage_unavailable
			? $this->storage_unavailable_error()
			: $this->input_error( $exception );
		// Take the refusal before the failure notice consumes it, so a signed response can carry it too (#1336).
		$lock_holder = WordPressUpdaterLock::take_refusal();
		$error       = $this->record_failure( $exception, $action, 'credential_profile', $actionable_error );
		$this->dashboard->name_refusing_lock_owner( $lock_holder );
		$htmx_request = $this->is_htmx_request();
		$error_field  = $this->failure_field( $exception, $action );
		// Render the authorized native credential failure in this POST so its
		// allowlisted draft never needs a redirect, URL payload or persisted store.
		if ( 'save-access-profile' === $action && ! $htmx_request ) {
			if ( $provider instanceof ProviderCode && null !== $error_field ) {
				self::$pending_field_errors[ $provider->value ] = array( $error_field => $error );
			}
			return;
		}
		if ( 'save-webhook-profile' === $action && ! $htmx_request && $provider instanceof ProviderCode ) {
			$field = $error_field;
			if ( null !== $field ) {
				$form_source                                       = 'manual_setup' === ( $submitted_request['form_source'] ?? null )
					? 'manual_setup'
					: 'webhook_editor';
				self::$pending_webhook_failure[ $provider->value ] = array(
					'id'           => $id ?? '',
					'label'        => is_string( $submitted_request['label'] ?? null ) ? sanitize_text_field( wp_unslash( $submitted_request['label'] ) ) : '',
					'scope'        => is_string( $submitted_request['scope'] ?? null ) ? sanitize_key( wp_unslash( $submitted_request['scope'] ) ) : '',
					'target'       => is_string( $submitted_request['target'] ?? null ) ? sanitize_text_field( wp_unslash( $submitted_request['target'] ) ) : '',
					'form_source'  => $form_source,
					'error'        => $error,
					'field_errors' => array( $field => $error ),
				);
				return;
			}
		}
		if ( 'delete-access-profile' === $action
			&& ! $htmx_request
			&& $provider instanceof ProviderCode
			&& is_string( $id )
			&& '' !== $id
			&& $exception instanceof CredentialRequestException
			&& 'replacement_id' === $exception->field ) {
			self::$pending_confirm[ $provider->value ]      = array(
				'kind' => 'delete-credential',
				'id'   => $id,
			);
			self::$pending_field_errors[ $provider->value ] = array( 'replacement_id' => $error );
			return;
		}
		if ( 'swap-access-profile' === $action
			&& ! $htmx_request
			&& $provider instanceof ProviderCode
			&& is_string( $id )
			&& '' !== $id
			&& $exception instanceof CredentialRequestException
			&& in_array( $exception->field, array( 'replacement_id', 'transfer_public_lookup' ), true ) ) {
			self::$pending_confirm[ $provider->value ]      = array(
				'kind' => 'swap-credential',
				'id'   => $id,
			);
			self::$pending_field_errors[ $provider->value ] = array( $exception->field => $error );
			return;
		}
		if ( null === $request || null === $this->interaction ) {
			if ( $htmx_request ) {
				$this->respond_to_htmx_error(
					null !== $actionable_error ? 422 : 500,
					$error,
					$this->profile_error_region( $action, $submitted_request ),
					$error_field
				);
			}
			return;
		}
		if ( null !== $actionable_error ) {
			$this->interaction->respond_to_provider_profile_validation_failure(
				$request,
				$this->bounded_interaction_error( $error, $storage_unavailable ),
				$error_field
			);
		}
		$this->interaction->respond_to_provider_profile_unexpected_failure( $request, $lock_holder );
	}
	private function storage_unavailable_error(): string {
		/* translators: Keep under 255 UTF-8 bytes so signed admin interaction notices can display this guidance verbatim. */
		$translated = __( 'Encrypted credential storage is unavailable. Open Secure credential storage in Settings to set it up or repair it.', 'ran-booster' );

		return 1 === preg_match( '/[^\p{Z}\p{C}\s]/u', $translated )
			? $translated
			: self::STORAGE_UNAVAILABLE_FALLBACK;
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
			return self::STORAGE_UNAVAILABLE_FALLBACK;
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
			: 'Booster could not complete the credential request.';
	}
	private function is_htmx_request(): bool {
		$header = $_SERVER['HTTP_HX_REQUEST'] ?? null;

		return is_string( $header ) && 'true' === strtolower( trim( $header ) );
	}
	private function record_failure( \Throwable $exception, string $operation, string $step, ?string $error ): string {
		$error ??= __( 'Booster could not complete the credential request.', 'ran-booster' );
		$this->dashboard->add_failure_message(
			new \WP_Error( 'ran_booster_credentials_error', $error ),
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
				InvalidCredentialInput::INVALID_CONFIGURATION    => 'Enter the credential secret again when changing a host setting.' === $exception->getMessage()
					? 'secret'
					: null,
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
	private function provider_code( array $request ): ProviderCode {
		try {
			if ( ! is_string( $request['provider'] ?? null ) ) {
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
	private function provider_admin( ProviderCode $provider ): ProviderAdminMetadata {
		try {
			$admin = $this->providers->get( $provider )->get_metadata()->admin;
		} catch ( \Throwable ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed translated failure text is escaped by the controller response boundary, not when thrown.
			throw new CredentialRequestException( __( 'Choose a supported Git provider.', 'ran-booster' ) );
		}
		if ( null === $admin ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed translated failure text is escaped by the controller response boundary, not when thrown.
			throw new CredentialRequestException( __( 'Git provider settings are unavailable.', 'ran-booster' ) );
		}
		return $admin;
	}
	protected function respond_to_htmx_public_lookup_profile( string $provider, ?string $message, ?string $error, int $status ): never {
		status_header( $status );
		$this->emit_success_header( $message );
		echo $this->dashboard->render_public_lookup_profile_region( $provider, $error ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Core-owned, escaped view fragment.
		exit;
	}

	protected function respond_to_htmx_credential_validation( string $credential_id, ?string $message, ?string $error, int $status ): never {
		status_header( $status );
		$this->emit_success_header( $message );
		$credential_health_id          = $credential_id;
		$credential_validation_message = $message;
		$credential_validation_error   = $error;
		$credential_health_label       = __( 'Expiry unknown', 'ran-booster' );
		$credential_health_label_oob   = true;
		try {
			$provider = $this->validation_response_provider;
			if ( null !== $provider ) {
				$profile = $this->secrets->credential_profiles( $provider )[ $credential_id ] ?? null;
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
	private function profile_error_region( string $action, array $request ): ?string {
		if ( 'save-webhook-profile' === $action && 'manual_setup' === ( $request['form_source'] ?? null ) ) {
			return self::MANUAL_WEBHOOK_ERROR_REGION;
		}

		return self::PROFILE_ERROR_REGIONS[ $action ] ?? null;
	}

	protected function respond_to_htmx_error( int $status, string $message, ?string $error_region_id = null, ?string $error_field = null ): never {
		\RAN\Admin\Component\NonceField::respond_htmx_error(
			$status,
			$message,
			$error_region_id,
			$this->emit_htmx_status( ... ),
			$this->emit_htmx_header( ... ),
			$this->terminate_htmx_response( ... ),
			$error_field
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
	private function emit_success_header( ?string $message ): void {
		if ( null !== $message ) {
			header(
				'HX-Trigger-After-Swap: ' . wp_json_encode(
					array( 'ran-booster:admin-mutation-success' => array( 'message' => $message ) )
				)
			);
		}
	}
}
