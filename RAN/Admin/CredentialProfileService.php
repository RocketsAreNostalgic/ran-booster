<?php
/**
 * Domain mutations, live validation, and public-lookup selection for repository credentials.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Admin;

use RAN\Activity\{ActivityRequest, ActivityStore};
use RAN\Deployment\{PackageMutationGuard, RepositoryBranchCheckEvidenceStore};
use RAN\Logging\BoosterLogger;
use RAN\RepositoryProvider\{Admin\ProviderAdminMetadata, CredentialExpiryReport, CredentialValidationResult, CredentialValidator, InvalidCredentialInput, ProviderCode, ProviderCredentialPolicySupplier, ProviderRegistry, RepositoryBrowser, UnsupportedProviderCapability};
use RAN\Secrets\{SecretsFile, SecretsStorageProvisioner};
use RAN\Settings\PublicRepositoryLookupProfileStore;
use RAN\Storage\CredentialUsageReader;
use RAN\WordPress\{ReleaseRecheck, WordPressUpdaterLock};

/**
 * Owns repository access credential CRUD, live provider validation, package reassignment,
 * and default public-lookup selection independent of HTTP and HTMX transport.
 *
 * @internal Headless credential-profile domain service owned by Core.
 */
final readonly class CredentialProfileService {
	public const string DEFAULT_PUBLIC_REPLACEMENT = ':default';

	public function __construct(
		private ProviderRegistry $providers,
		private SecretsFile $secrets,
		private WordPressUpdaterLock $updater_lock,
		private CredentialUsageReader $credential_usage,
		private PublicRepositoryLookupProfileStore $public_lookup_profiles,
		private CredentialExpiryObservationStore $expiry_observations,
		private RepositoryBranchCheckEvidenceStore $branch_check_evidence,
		private ?SecretsStorageProvisioner $secrets_storage = null,
		private ?ActivityStore $activity = null
	) {}

	/**
	 * Validate a non-empty HTTPS credential field URL without percent-stripping sanitize_text_field().
	 *
	 * @internal Shared between credential validation, native error drafts, and profile projections.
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
			&& 'https' === strtolower( (string) ( $parts['scheme'] ?? '' ) )
			&& '' !== (string) ( $parts['host'] ?? '' );
	}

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
	 * Validate credential save input without persisting or echoing secrets.
	 *
	 * @param array<mixed, mixed> $submitted_configuration Unslashed configuration fields submitted for the credential kind.
	 * @return array<string, string> Map of field name to translated validation error message.
	 */
	public function validate_save_input( ProviderCode $provider, ?string $id, string $label, string $kind, array $submitted_configuration, #[\SensitiveParameter] string $secret, bool $manual_expiry_submitted = false, mixed $raw_expires_on = null, bool $self_destruct = false ): array {
		try {
			return $this->prepare_save_input( $provider, $id, $label, $kind, $submitted_configuration, $secret, $manual_expiry_submitted, $raw_expires_on, $self_destruct )['errors'];
		} catch ( \Throwable ) {
			return array();
		}
	}

	/**
	 * Single source of validation and normalization for both validate_save_input() and save().
	 *
	 * @param array<mixed, mixed> $submitted_configuration
	 * @return array{errors: array<string, string>, input_failure: ?InvalidCredentialInput, admin: ProviderAdminMetadata, kind_metadata: ?\RAN\RepositoryProvider\Admin\CredentialKindMetadata, configuration: array<string, mixed>, manual_expiry: ?string, existing_manual_expiry: ?string, provider_expiry: ?string, manual_expiry_is_provider_fallback: bool}
	 */
	private function prepare_save_input( ProviderCode $provider, ?string $id, string $label, string $kind, array $submitted_configuration, #[\SensitiveParameter] string $secret, bool $manual_expiry_submitted, mixed $raw_expires_on, bool $self_destruct ): array {
		$admin         = self::require_provider_admin( $this->providers, $provider );
		$errors        = array();
		$input_failure = null;
		$kind_metadata = $admin->get_credential_kind( $kind );
		if ( '' === trim( $label ) ) {
			$errors['label'] = __( 'Enter a label for this credential.', 'ran-booster' );
		}
		if ( null === $kind_metadata ) {
			$errors['kind'] = __( 'Choose a supported credential type.', 'ran-booster' );
		}
		$configuration     = array();
		$has_config_errors = false;
		foreach ( $kind_metadata->fields ?? array() as $field ) {
			$value                        = $submitted_configuration[ $field->key ] ?? '';
			$configuration[ $field->key ] = is_string( $value )
				? ( 'url' === $field->type ? trim( $value, ' ' ) : sanitize_text_field( $value ) )
				: '';
			$field_error                  = match ( true ) {
				$field->required && '' === trim( $configuration[ $field->key ] ) => __( 'Complete every required credential field.', 'ran-booster' ),
				'email' === $field->type && '' !== $configuration[ $field->key ] && false === filter_var( $configuration[ $field->key ], FILTER_VALIDATE_EMAIL ) => __( 'Enter a valid account email address.', 'ran-booster' ),
				'url' === $field->type && '' !== $configuration[ $field->key ] && ! self::is_valid_credential_url( $configuration[ $field->key ] ) => __( 'Enter a valid URL.', 'ran-booster' ),
				default => null,
			};
			if ( null !== $field_error ) {
				$has_config_errors                        = true;
				$errors[ 'configuration.' . $field->key ] = $field_error;
			}
		}
		if ( null === $id && '' === $secret ) {
			$errors['secret'] = __( 'Enter the credential secret.', 'ran-booster' );
		}
		$normalized_config = $configuration;
		if ( null !== $kind_metadata && ! $has_config_errors ) {
			try {
				$normalized_config = $this->normalize_submitted_configuration( $provider, $label, $kind, $configuration, $secret );
			} catch ( InvalidCredentialInput $failure ) {
				$input_failure = $failure;
				if ( InvalidCredentialInput::INVALID_SECRET_SHAPE === $failure->reason ) {
					$errors['secret'] = $failure->getMessage();
				} elseif ( InvalidCredentialInput::CREDENTIAL_KIND_MISMATCH === $failure->reason ) {
					$errors['kind'] = $failure->getMessage();
				}
			}
		}
		$manual_expiry = null;
		if ( $manual_expiry_submitted ) {
			if ( ! is_string( $raw_expires_on ) ) {
				$errors['expires_on'] = __( 'Enter a valid credential expiry date.', 'ran-booster' );
			} else {
				$manual_expiry = trim( $raw_expires_on );
				$manual_expiry = '' === $manual_expiry ? null : $manual_expiry;
				if ( null !== $manual_expiry && ( 1 !== preg_match( '/\A(\d{4})-(\d{2})-(\d{2})\z/D', $manual_expiry, $p ) || ! checkdate( (int) $p[2], (int) $p[3], (int) $p[1] ) ) ) {
					$errors['expires_on'] = __( 'Enter a valid expiry / removal date.', 'ran-booster' );
				}
			}
		}
		$existing_manual_expiry = null;
		$provider_expiry        = null;
		if ( null !== $id ) {
			try {
				$obs                    = $this->expiry_observations->get( $provider->value, $id );
				$existing_manual_expiry = is_string( $obs['manual_expires_on'] ?? null ) && '' !== $obs['manual_expires_on'] ? $obs['manual_expires_on'] : null;
				$provider_expiry        = is_string( $obs['provider_expires_at'] ?? null ) && '' !== $obs['provider_expires_at'] ? substr( $obs['provider_expires_at'], 0, 10 ) : null;
			} catch ( \RuntimeException ) {
				$existing_manual_expiry = null;
			}
		}
		if ( ! isset( $errors['expires_on'] ) ) {
			$expiry_error = match ( true ) {
				'' === $secret && null !== $manual_expiry && null !== $provider_expiry && $manual_expiry > $provider_expiry => __( 'The expiry / removal date cannot be later than the expiry reported by the Git provider.', 'ran-booster' ),
				$self_destruct && null === $manual_expiry => __( 'Enter an expiry / removal date before enabling automatic removal.', 'ran-booster' ),
				$self_destruct && $manual_expiry < gmdate( 'Y-m-d' ) => __( 'The automatic removal date must be today or a future date (UTC).', 'ran-booster' ),
				default => null,
			};
			if ( null !== $expiry_error ) {
				$errors['expires_on'] = $expiry_error;
			}
		}
		if ( null !== $id && '' === $secret && null !== $kind_metadata && ! $has_config_errors && ! isset( $errors['secret'] ) ) {
			try {
				$existing_profile = $this->secrets->credential_profiles( $provider )[ $id ] ?? null;
			} catch ( \Throwable ) {
				$existing_profile = null;
			}
			if ( is_array( $existing_profile ) && $this->host_change_requires_secret( $admin, $kind_metadata, $existing_profile, $kind, $normalized_config ) ) {
				$errors['secret'] = __( 'Enter the credential secret again when changing a host setting.', 'ran-booster' );
			}
		}

		return array(
			'errors'                             => $errors,
			'input_failure'                      => $input_failure,
			'admin'                              => $admin,
			'kind_metadata'                      => $kind_metadata,
			'configuration'                      => $normalized_config,
			'manual_expiry'                      => $manual_expiry,
			'existing_manual_expiry'             => $existing_manual_expiry,
			'provider_expiry'                    => $provider_expiry,
			'manual_expiry_is_provider_fallback' => '' === $secret && null === $existing_manual_expiry && null !== $provider_expiry && $manual_expiry === $provider_expiry,
		);
	}

	/**
	 * Strip omitted optional host-determining keys matching an existing profile so metadata edits do not drift.
	 *
	 * @param array<string, mixed> $existing_profile
	 * @param array<string, mixed> $configuration
	 * @return array<string, mixed>
	 */
	private function prune_unset_optional_host_fields( \RAN\RepositoryProvider\Admin\CredentialKindMetadata $kind_metadata, array $existing_profile, string $kind, array $configuration ): array {
		if ( ( $existing_profile['kind'] ?? null ) !== $kind ) {
			return $configuration;
		}
		$existing_config = is_array( $existing_profile['configuration'] ?? null ) ? $existing_profile['configuration'] : array();
		foreach ( $kind_metadata->fields as $field ) {
			if ( $field->host_determining && ! $field->required && '' === ( $configuration[ $field->key ] ?? '' ) && ! array_key_exists( $field->key, $existing_config ) ) {
				unset( $configuration[ $field->key ] );
			}
		}

		return $configuration;
	}

	/**
	 * @param array<string, mixed> $existing_profile
	 * @param array<string, mixed> $configuration
	 */
	private function host_change_requires_secret( ProviderAdminMetadata $admin, \RAN\RepositoryProvider\Admin\CredentialKindMetadata $kind_metadata, array $existing_profile, string $kind, array $configuration ): bool {
		return $this->host_determining_fields_changed(
			$admin,
			$existing_profile,
			$kind,
			$this->prune_unset_optional_host_fields( $kind_metadata, $existing_profile, $kind, $configuration )
		);
	}

	/**
	 * Validate, optionally pre-check against the provider in memory, and persist under lock a repository access credential.
	 *
	 * @param array<mixed, mixed> $submitted_configuration Unslashed configuration fields submitted for the credential kind.
	 * @return array{id: string, message: string, warning: bool}
	 * @throws CredentialRequestException When credential input, expiry policy, host-field policy, definite provider rejection, or read-back fails.
	 */
	public function save(
		ProviderCode $provider,
		?string $id,
		string $label,
		string $kind,
		array $submitted_configuration,
		#[\SensitiveParameter] string $secret,
		bool $manual_expiry_submitted = false,
		mixed $raw_expires_on = null,
		bool $self_destruct = false
	): array {
		$prepared = $this->prepare_save_input( $provider, $id, $label, $kind, $submitted_configuration, $secret, $manual_expiry_submitted, $raw_expires_on, $self_destruct );
		if ( null !== $prepared['input_failure'] && array() === array_diff_key(
			$prepared['errors'],
			array(
				'secret' => true,
				'kind'   => true,
			)
		) ) {
			throw $prepared['input_failure'];
		}
		if ( array() !== $prepared['errors'] ) {
			$first_field = (string) array_key_first( $prepared['errors'] );
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed translated failure text is escaped by the controller response boundary, not when thrown.
			throw new CredentialRequestException( $prepared['errors'][ $first_field ], field: $first_field );
		}
		$admin         = $prepared['admin'];
		$kind_metadata = $prepared['kind_metadata'];
		assert( null !== $kind_metadata );
		$configuration                      = $prepared['configuration'];
		$manual_expiry                      = $prepared['manual_expiry'];
		$existing_manual_expiry             = $prepared['existing_manual_expiry'];
		$provider_expiry                    = $prepared['provider_expiry'];
		$manual_expiry_is_provider_fallback = $prepared['manual_expiry_is_provider_fallback'];

		// Pre-check secret-changing saves in memory before acquiring updater_lock or writing to disk (#1842).
		$pre_check = null;
		if ( '' !== $secret ) {
			if ( null !== $id ) {
				$existing_before_check = $this->secrets->credential_profiles( $provider )[ $id ] ?? null;
				if ( ! is_array( $existing_before_check ) || ! empty( $existing_before_check['immutable'] ) || 'file' !== ( $existing_before_check['source'] ?? null ) ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed translated failure text is escaped by the controller response boundary, not when thrown.
					throw new CredentialRequestException( __( 'That repository credential is no longer available to edit. Reload the page and choose a saved credential.', 'ran-booster' ) );
				}
			}
			$pre_check = $this->pre_validate_secret(
				$provider,
				$id,
				array(
					'label'         => $label,
					'kind'          => $kind,
					'configuration' => $configuration,
					'self_destruct' => $self_destruct,
					'destroy_on'    => $self_destruct ? $manual_expiry : null,
				),
				$secret
			);
		}

		$saved_id = '';
		$warning  = false;
		$message  = $this->updater_lock->run(
			function () use ( $provider, $admin, $kind_metadata, $id, $secret, $label, $kind, $configuration, $self_destruct, $manual_expiry_submitted, $manual_expiry, $existing_manual_expiry, $provider_expiry, $manual_expiry_is_provider_fallback, $pre_check, &$saved_id, &$warning ): string {
				$existing_profile = null === $id ? null : ( $this->secrets->credential_profiles( $provider )[ $id ] ?? null );
				if ( null !== $id && ( ! is_array( $existing_profile ) || ! empty( $existing_profile['immutable'] ) || 'file' !== ( $existing_profile['source'] ?? null ) ) ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed translated failure text is escaped by the controller response boundary, not when thrown.
					throw new CredentialRequestException( __( 'That repository credential is no longer available to edit. Reload the page and choose a saved credential.', 'ran-booster' ) );
				}
				if ( is_array( $existing_profile ) ) {
					$configuration = $this->prune_unset_optional_host_fields( $kind_metadata, $existing_profile, $kind, $configuration );
					if ( '' === $secret && $this->host_determining_fields_changed( $admin, $existing_profile, $kind, $configuration ) ) {
						// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed translated failure text is escaped by the controller response boundary, not when thrown.
						throw new CredentialRequestException( __( 'Enter the credential secret again when changing a host setting.', 'ran-booster' ), field: 'secret' );
					}
				}
				$is_replacement            = is_array( $existing_profile ) && '' !== $secret;
				$existing_destroy_on       = is_array( $existing_profile )
					&& ! empty( $existing_profile['self_destruct'] )
					&& is_string( $existing_profile['destroy_on'] ?? null )
					&& '' !== $existing_profile['destroy_on']
					? $existing_profile['destroy_on']
					: null;
				$existing_displayed_expiry = $existing_destroy_on ?? $existing_manual_expiry ?? $provider_expiry;
				// Without JavaScript, replacing a secret from the unified Edit form still submits the replaced token's prefilled date; ignore it so stale expiry never carries over.
				$stale_prefilled_expiry = $is_replacement
					&& ! $self_destruct
					&& null !== $manual_expiry
					&& $manual_expiry === $existing_displayed_expiry;
				$access_changed         = is_array( $existing_profile )
					&& ( $is_replacement
						|| ( $existing_profile['kind'] ?? null ) !== $kind
						|| ! is_array( $existing_profile['configuration'] ?? null )
						|| $configuration !== $existing_profile['configuration'] );
				if ( $access_changed && null !== $id ) {
					$this->branch_check_evidence->bump_profile_generation( $provider->value, $id );
					ReleaseRecheck::clear_conditional_etags();
				}
				$saved           = SecretsStorageProvisioner::save_with_auto_provision(
					$this->secrets,
					fn (): string => $this->secrets->save_credential(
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
						null !== $id
					),
					$this->secrets_storage,
					on_failure: CredentialRequestException::storage_setup_failed( ... )
				);
				$saved_id        = $saved['id'];
				$storage_created = $saved['storage_created'];
				$saved_profile   = $this->secrets->credential_profiles( $provider )[ $saved_id ] ?? null;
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
				if ( $manual_expiry_submitted && ! $manual_expiry_is_provider_fallback && ! $stale_prefilled_expiry ) {
					$this->expiry_observations->set_manual_expiry( $provider->value, $saved_id, $manual_expiry );
				}
				if ( null !== $pre_check && null !== $pre_check['result'] && $pre_check['result']->is_valid() && null !== $pre_check['result']->expiry ) {
					try {
						$material_tag = $this->secrets->credential_material_tag( $provider, $saved_id );
					} catch ( \Throwable ) {
						$material_tag = null;
					}
					$this->record_valid_expiry( $provider, $saved_id, $pre_check['result']->expiry, $material_tag );
				}
				$base_message = match ( true ) {
					$self_destruct  => __( 'Repository credential saved with automatic removal enabled.', 'ran-booster' ),
					$is_replacement => __( 'Repository credential replaced.', 'ran-booster' ),
					default         => __( 'Repository credential saved.', 'ran-booster' ),
				};
				$full_message                       = $storage_created
					? __( 'Encrypted storage created.', 'ran-booster' ) . ' ' . $base_message
					: $base_message;
				[ $check_sentence, $check_warning ] = $this->format_pre_check_outcome( $provider, $pre_check );
				if ( '' !== $check_sentence ) {
					$full_message .= ' ' . $check_sentence;
				}
				$warning = $check_warning;

				return $full_message;
			},
			owner_operation: 'credential_save'
		);

		return array(
			'id'      => $saved_id,
			'message' => $message,
			'warning' => $warning,
		);
	}

	/**
	 * Check a saved credential with its provider, recording its Activity entry, failure log, and expiry observation.
	 * Returns null when the provider cannot check credentials.
	 */
	public function check_credential( ProviderCode $provider, string $id ): ?CredentialValidationResult {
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
			$this->record_valid_expiry( $provider, $id, $result->expiry, $material_tag );
		}

		return $result;
	}

	private function record_valid_expiry( ProviderCode $provider, string $id, CredentialExpiryReport $expiry, ?string $material_tag ): void {
		$skipped = 'material_tag_unavailable';
		if ( null !== $material_tag ) {
			$current = $this->expiry_observations->record_provider_expiry(
				$provider->value,
				$id,
				$expiry,
				gmdate( 'Y-m-d\\TH:i:s\\Z' ),
				$material_tag
			);
			// A configured constant is read-only, and validation never writes the sidecar while file changes are disallowed.
			if ( SecretsFile::CONSTANT_PROFILE !== $id && $expiry->is_known() && is_string( $expiry->expires_at ) && ! PackageMutationGuard::file_mods_disabled() ) {
				$current = $this->secrets->record_credential_provider_expiry(
					$provider,
					$id,
					substr( $expiry->expires_at, 0, 10 ),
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

	/**
	 * Validate and persist a provider's default public repository lookup credential (or anonymous access).
	 *
	 * @throws CredentialRequestException When the provider does not support default public lookup or the profile is invalid.
	 */
	public function save_public_lookup_profile( ProviderCode $provider, mixed $raw_profile_id ): string {
		try {
			$browser = $this->providers->require_capability( $provider, RepositoryBrowser::class );
		} catch ( UnsupportedProviderCapability ) {
			$browser = null;
		}
		if ( true !== $browser?->get_public_repository_browse_metadata()?->supports_provider_default_profile ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed translated failure text is escaped by the controller response boundary, not when thrown.
			throw new CredentialRequestException( __( 'A default public repository lookup profile is unavailable for this Git provider.', 'ran-booster' ) );
		}
		$valid_profile = is_string( $raw_profile_id )
			&& ( '' === $raw_profile_id
				|| ( 1 === preg_match( '/^[A-Za-z0-9_-]{3,64}$/D', $raw_profile_id )
					&& ! empty( $this->secrets->credential_profiles( $provider )[ $raw_profile_id ]['configured'] ) ) );
		if ( ! $valid_profile ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed translated failure text is escaped by the controller response boundary, not when thrown.
			throw new CredentialRequestException( __( 'Choose Anonymous or a saved repository credential.', 'ran-booster' ) );
		}
		$this->branch_check_evidence->bump_provider_generation( $provider->value );
		ReleaseRecheck::clear_conditional_etags();
		$this->public_lookup_profiles->set( $provider->value, '' === $raw_profile_id ? null : $raw_profile_id );

		return '' === $raw_profile_id
			? __( 'Public repository lookup will use anonymous access.', 'ran-booster' )
			: __( 'Default public repository lookup profile saved.', 'ran-booster' );
	}

	/**
	 * Verify that $id names an existing mutable file-backed repository credential for $provider.
	 *
	 * @throws CredentialRequestException When the credential ID is missing or not removable.
	 */
	public function assert_removable( ProviderCode $provider, ?string $id ): string {
		if ( null === $id ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed translated failure text is escaped by the controller response boundary, not when thrown.
			throw new CredentialRequestException( __( 'Choose a repository credential to remove.', 'ran-booster' ) );
		}
		$this->assert_removable_profile( $this->secrets->credential_profiles( $provider )[ $id ] ?? null );

		return $id;
	}

	/**
	 * Verify that $id names an existing repository credential eligible for swapping.
	 *
	 * @throws CredentialRequestException When the credential ID is missing or unknown.
	 */
	public function assert_swappable( ProviderCode $provider, ?string $id ): string {
		if ( null === $id ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed translated failure text is escaped by the controller response boundary, not when thrown.
			throw new CredentialRequestException( __( 'Choose a repository credential to swap.', 'ran-booster' ) );
		}
		$this->assert_swappable_profile( $this->secrets->credential_profiles( $provider )[ $id ] ?? null );

		return $id;
	}

	/**
	 * Swap connected packages (and optionally the default public-lookup slot) to another credential without deleting the source.
	 *
	 * @throws CredentialRequestException When source, usage, replacement, or public-lookup transition checks fail.
	 */
	public function swap( ProviderCode $provider, ?string $id, ?string $replacement_id = null, bool $transfer_public_lookup = false ): string {
		if ( null === $id ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed translated failure text is escaped by the controller response boundary, not when thrown.
			throw new CredentialRequestException( __( 'Choose a repository credential to swap.', 'ran-booster' ) );
		}

		return $this->updater_lock->run(
			function () use ( $provider, $id, $replacement_id, $transfer_public_lookup ): string {
				$profiles = $this->secrets->credential_profiles( $provider );
				$this->assert_swappable_profile( $profiles[ $id ] ?? null );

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

				$reassigned_count = $usage_count > 0 ? $this->credential_usage->reassign( $provider, $id, $replacement_id ) : 0;
				$lookup_outcome   = $this->transition_public_lookup_default( $provider, $id, $replacement_id, $holds_public_lookup && $transfer_public_lookup, 'swap-access-profile' );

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
					$this->invalidate_branch_evidence( $provider, 'swap-access-profile', 'repository branch evidence invalidation failed after credential swap', $reassigned_count > 0 ? $id : null );
				}

				if ( $reassigned_count > 0 ) {
					$message = sprintf(
						/* translators: 1: number of connected packages reassigned, 2: replacement credential label. */
						_n( '%1$d connected package now uses %2$s. The previous credential was kept.', '%1$d connected packages now use %2$s. The previous credential was kept.', $reassigned_count, 'ran-booster' ),
						$reassigned_count,
						$replacement_label
					);
					$suffix = $this->public_lookup_outcome_suffix( $lookup_outcome, $replacement_label );

					return '' !== $suffix ? $message . ' ' . $suffix : $message;
				}
				if ( 'transferred' === $lookup_outcome ) {
					return sprintf(
						/* translators: %s: replacement credential label. */
						__( 'Public repository lookup now uses %s. The previous credential was kept.', 'ran-booster' ),
						$replacement_label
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
	 * Remove a file-backed repository credential under lock, reassigning connected packages and updating default public lookup first.
	 *
	 * @return array{message: string, warning: bool}
	 * @throws CredentialRequestException When profile, replacement, reassignment, or deletion verification fails.
	 */
	public function delete( ProviderCode $provider, ?string $id, ?string $replacement_id = null, bool $transfer_public_lookup = false ): array {
		if ( null === $id ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed translated failure text is escaped by the controller response boundary, not when thrown.
			throw new CredentialRequestException( __( 'Choose a repository credential to remove.', 'ran-booster' ) );
		}

		try {
			$result = $this->updater_lock->run(
				function () use ( $provider, $id, $replacement_id, $transfer_public_lookup ): array {
					$profiles = $this->secrets->credential_profiles( $provider );
					$this->assert_removable_profile( $profiles[ $id ] ?? null );

					$has_constant        = isset( $profiles[ SecretsFile::CONSTANT_PROFILE ] );
					$usage_count         = $this->credential_usage->read( $provider, $id )['total'];
					$holds_public_lookup = $id === $this->public_lookup_profiles->get_fresh( $provider->value );
					$reassigned_count    = 0;
					$reassigned_public   = false;
					$private_affected    = 0;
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
						$reassigned_public = self::DEFAULT_PUBLIC_REPLACEMENT === $replacement_id;
						if ( ! $reassigned_public ) {
							$replacement_label = $this->require_replacement_credential_label( $profiles, $id, $replacement_id );
						} else {
							$private_affected = $this->credential_usage->count_private( $provider, $id );
						}
						$this->secrets->assert_managed_storage_ready();
						$reassigned_count = $this->credential_usage->reassign( $provider, $id, $reassigned_public ? null : $replacement_id );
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
					$lookup_outcome = $this->transition_public_lookup_default( $provider, $id, $transfer_target_id, $holds_public_lookup, 'delete-access-profile' );

					$this->expiry_observations->reset_for_replacement( $provider->value, $id );
					$this->invalidate_branch_evidence( $provider, 'delete-access-profile', 'repository branch evidence invalidation failed after credential removal', $id );
					$lookup_suffix      = $this->public_lookup_outcome_suffix( $lookup_outcome, $replacement_label );
					$private_loses_auth = $reassigned_public && $reassigned_count > 0 && $private_affected > 0 && ! $has_constant;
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
						if ( $private_loses_auth ) {
							$message .= ' ' . __( 'Private packages will not authenticate until assigned a saved credential.', 'ran-booster' );
						}
					} else {
						$message = __( 'Repository credential removed.', 'ran-booster' );
					}

					return array(
						'message' => '' !== $lookup_suffix ? $message . ' ' . $lookup_suffix : $message,
						'warning' => $private_loses_auth,
					);
				},
				owner_operation: 'credential_delete'
			);
		} catch ( \Throwable $failure ) {
			BoosterLogger::log_exception(
				'Repository credential removal failed.',
				$failure,
				array(
					'source'       => 'admin',
					'operation'    => 'credential_profile',
					'step'         => 'credential_delete',
					'provider'     => $provider->value,
					'outcome_code' => 'credential_delete_failed',
				)
			);
			$this->record_credential_delete_activity( $provider, $id, false );
			throw $failure;
		}
		BoosterLogger::log(
			'Repository credential removed.',
			array(
				'source'       => 'admin',
				'operation'    => 'credential_profile',
				'step'         => 'credential_delete',
				'provider'     => $provider->value,
				'outcome_code' => 'credential_deleted',
			)
		);
		$this->record_credential_delete_activity( $provider, $id, true );

		return $result;
	}

	/**
	 * Pre-validate a newly submitted or replacement secret in memory before acquiring updater_lock or writing to disk.
	 *
	 * @param array<string, mixed> $metadata
	 * @return array{result: ?CredentialValidationResult, thrown: bool}|null
	 * @throws CredentialRequestException When the provider definitively rejects the secret.
	 */
	private function pre_validate_secret(
		ProviderCode $provider,
		?string $id,
		array $metadata,
		#[\SensitiveParameter] string $secret
	): ?array {
		try {
			$validator = $this->providers->require_capability( $provider, CredentialValidator::class );
		} catch ( UnsupportedProviderCapability ) {
			return null;
		}

		$check = $this->secrets->with_temporary_credential(
			$provider,
			$metadata,
			$secret,
			function ( string $temporary_id ) use ( $provider, $id, $validator ): array {
				$activity_id = $this->begin_credential_activity( $provider, $id );
				try {
					$result = $validator->validate_credential( $temporary_id );
				} catch ( \Throwable $failure ) {
					$this->complete_credential_activity( $activity_id, null );
					BoosterLogger::log_provider_failure(
						'credential check before save failed',
						$failure,
						array(
							'operation' => 'credential_validation',
							'provider'  => $provider->value,
						)
					);

					return array(
						'result' => null,
						'thrown' => true,
					);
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

				return array(
					'result' => $result,
					'thrown' => false,
				);
			}
		);

		$result = $check['result'];
		if ( null !== $result && CredentialValidationResult::INVALID === $result->reason ) {
			$message = $result->get_display_message() ?? __( 'The repository provider rejected this credential.', 'ran-booster' );
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed core validation message escaped by the controller response boundary.
			throw new CredentialRequestException( $message, field: 'secret' );
		}

		return $check;
	}

	/**
	 * @param array{result: ?CredentialValidationResult, thrown: bool}|null $pre_check
	 * @return array{0: string, 1: bool}
	 */
	private function format_pre_check_outcome( ProviderCode $provider, ?array $pre_check ): array {
		if ( null === $pre_check ) {
			return array( '', false );
		}
		if ( $pre_check['thrown'] || null === $pre_check['result'] ) {
			return array(
				__( 'Booster could not check it with the Git provider. Use Validate to try again.', 'ran-booster' ),
				true,
			);
		}
		$result = $pre_check['result'];
		if ( ! $result->is_valid() ) {
			return array( (string) $result->get_display_message(), true );
		}
		$expires_at = $result->expiry?->expires_at;
		if ( is_string( $expires_at ) ) {
			return array(
				/* translators: %s is the credential expiry date formatted in the site's date format. */
				sprintf( __( 'It expires on %s.', 'ran-booster' ), PackageStatusProjection::format_site_date( $expires_at, true ) ),
				false,
			);
		}

		return array(
			/* translators: %s is the Git provider name. */
			sprintf( __( '%s accepted it but did not report an expiry date.', 'ran-booster' ), $this->providers->get( $provider )->get_metadata()->label ),
			false,
		);
	}

	private function record_credential_delete_activity( ProviderCode $provider, string $id, bool $succeeded ): void {
		if ( null === $this->activity ) {
			return;
		}
		try {
			$activity_id = $this->activity->begin(
				$provider->value,
				new ActivityRequest( 'credential.delete' ),
				array(
					'subject_type'     => 'provider',
					'subject_identity' => $provider->value,
					'adoption_token'   => null,
					'context'          => $this->branch_check_evidence->credential_context( $provider->value, $id ),
					'purpose'          => null,
					'provenance'       => 'core',
					'actor'            => function_exists( 'get_current_user_id' ) ? max( 0, (int) get_current_user_id() ) : 0,
				)
			);
			$this->activity->complete(
				$activity_id,
				$succeeded ? 'succeeded' : 'failed',
				$succeeded ? 'credential.deleted' : 'credential.delete_failed',
				$succeeded
					? __( 'Repository credential removed.', 'ran-booster' )
					: __( 'Repository credential could not be removed.', 'ran-booster' )
			);
		} catch ( \Throwable $failure ) {
			BoosterLogger::log_exception(
				'Credential removal Activity not recorded.',
				$failure,
				array(
					'operation' => 'credential.delete',
					'provider'  => $provider->value,
					'step'      => 'activity',
				)
			);
		}
	}

	private function begin_credential_activity( ProviderCode $provider, ?string $id ): ?int {
		return $this->activity?->begin(
			$provider->value,
			new ActivityRequest( 'credential.validate' ),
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
			'valid'   => 'succeeded',
			'invalid' => 'rejected',
			default   => 'failed',
		};
		$facts = array(
			'expiry_state' => null === $result?->expiry ? 'not_reported' : ( $result->expiry->is_known() ? 'known' : 'unknown' ),
			'expires_at'   => $result?->expiry?->expires_at,
		);
		if ( null !== $result?->failure?->source_code ) {
			$facts['source_code'] = $result->failure->source_code;
		}
		$this->activity?->complete( $id, $status, 'credential.' . ( $result->reason ?? 'validation_failed' ), facts: $facts );
	}

	/**
	 * Normalize submitted credential configuration once through the registered provider policy so
	 * host-determining checks, access-change checks, and post-save verification compare canonical values.
	 *
	 * @param array<string, string> $configuration
	 * @return array<string, mixed>
	 */
	private function normalize_submitted_configuration(
		ProviderCode $provider,
		string $label,
		string $kind,
		array $configuration,
		#[\SensitiveParameter] string $secret
	): array {
		$registered = $this->providers->get( $provider );
		if ( ! $registered instanceof ProviderCredentialPolicySupplier ) {
			return $configuration;
		}

		try {
			$normalized = $registered->get_credential_policy()->normalize_credential(
				array(
					'label'         => '' !== trim( $label ) ? $label : 'placeholder',
					'kind'          => $kind,
					'configuration' => $configuration,
				),
				'' !== $secret ? $secret : 'placeholder'
			);
		} catch ( InvalidCredentialInput $failure ) {
			if ( '' === $secret && InvalidCredentialInput::INVALID_CONFIGURATION !== $failure->reason ) {
				return $configuration;
			}
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Rebuild the closed failure so provider arguments never cross this boundary.
			throw new InvalidCredentialInput( $failure->reason, $failure->getMessage() );
		} catch ( \Throwable ) {
			if ( '' === $secret ) {
				return $configuration;
			}
			throw new \RuntimeException( 'Provider credential material could not be validated.' );
		}

		return is_array( $normalized['configuration'] ?? null ) ? $normalized['configuration'] : $configuration;
	}

	/**
	 * @param array<string, mixed> $existing_profile
	 * @param array<string, mixed> $configuration
	 */
	private function host_determining_fields_changed( ProviderAdminMetadata $admin, array $existing_profile, string $kind, array $configuration ): bool {
		$existing_kind   = is_string( $existing_profile['kind'] ?? null ) ? $existing_profile['kind'] : '';
		$existing_config = is_array( $existing_profile['configuration'] ?? null ) ? $existing_profile['configuration'] : array();
		$existing_keys   = $this->host_determining_field_keys( $admin, $existing_kind );
		$next_keys       = $this->host_determining_field_keys( $admin, $kind );
		if ( null === $existing_keys || null === $next_keys ) {
			return $existing_kind !== $kind || $existing_config !== $configuration;
		}
		if ( $existing_keys !== $next_keys || ( $existing_kind !== $kind && array() !== $next_keys ) ) {
			return true;
		}
		foreach ( $next_keys as $key ) {
			$had_key = array_key_exists( $key, $existing_config );
			$has_key = array_key_exists( $key, $configuration );
			if ( $had_key !== $has_key || ( $had_key && ( ! is_string( $existing_config[ $key ] ) || $configuration[ $key ] !== $existing_config[ $key ] ) ) ) {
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

	private function assert_removable_profile( mixed $profile ): void {
		if ( ! is_array( $profile ) || ! empty( $profile['immutable'] ) || 'file' !== ( $profile['source'] ?? null ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed translated failure text is escaped by the controller response boundary, not when thrown.
			throw new CredentialRequestException( __( 'Choose a saved repository credential to remove.', 'ran-booster' ) );
		}
	}

	private function assert_swappable_profile( mixed $profile ): void {
		if ( ! is_array( $profile ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed translated failure text is escaped by the controller response boundary, not when thrown.
			throw new CredentialRequestException( __( 'Choose a saved repository credential to swap.', 'ran-booster' ) );
		}
	}

	/** @param array<string, array<string, mixed>> $profiles Provider credential profiles keyed by ID. */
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
	private function transition_public_lookup_default( ProviderCode $provider, string $source_id, ?string $target_id, bool $should_update, string $operation ): string {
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

		return ! $applied ? 'skipped' : ( null === $target_id ? 'cleared' : 'transferred' );
	}

	/** @param 'unchanged'|'transferred'|'cleared'|'skipped'|'failed' $outcome */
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

	private function invalidate_branch_evidence( ProviderCode $provider, string $operation, string $failure_message, ?string $profile_id = null ): void {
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
		ReleaseRecheck::clear_conditional_etags();
	}

	/**
	 * Resolve a supported provider's admin metadata or throw an administrator-facing validation error.
	 *
	 * @internal Shared between credential and webhook profile services.
	 * @throws CredentialRequestException When the provider is unknown or exposes no admin settings metadata.
	 */
	public static function require_provider_admin( ProviderRegistry $providers, ProviderCode $provider ): ProviderAdminMetadata {
		try {
			$admin = $providers->get( $provider )->get_metadata()->admin;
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
}
