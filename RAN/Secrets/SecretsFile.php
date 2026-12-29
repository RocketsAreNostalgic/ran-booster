<?php
/**
 * Encrypted sidecar credential and webhook secret storage outside WordPress options.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Secrets;

use RAN\Portability\BlueprintCredential;
use RAN\Portability\PackageBlueprint;
use RAN\Portability\PortableCredentialProjector;
use RAN\RepositoryProvider\InvalidCredentialInput;
use RAN\RepositoryProvider\InvalidWebhookInput;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderCredentialPolicy;
use RAN\RepositoryProvider\ProviderCredentialStore;
use RAN\RepositoryProvider\ProviderSecretPolicyCatalog;
use RAN\RepositoryProvider\WebhookVerificationSchemePolicy;
use RAN\Settings\GeneralPreferenceStore;
use RAN\Webhook\SignedWebhookVerifier;
use RuntimeException;

/**
 * Stores provider credentials outside the plugin and WordPress database.
 *
 * Deployment constants are runtime-only overlays. File records use a
 * provider-scoped, versioned schema so a credential ID has meaning only with
 * its provider and secret material is never returned by display APIs.
 *
 * @phpstan-import-type StoredCredential from SecretsDocumentCodec
 * @phpstan-import-type StoredWebhook from SecretsDocumentCodec
 * @phpstan-import-type SecretsDocument from SecretsDocumentCodec
 * @phpstan-import-type ConstantCredential from SecretsDocumentCodec
 * @phpstan-import-type FileCredential from SecretsDocumentCodec
 * @phpstan-type CredentialProfile array{id:string,provider:string,label:string,kind:string,configuration:array<array-key,mixed>,source:'constant'|'file'|'temporary',immutable:bool,configured:true,self_destruct:bool,destroy_on:string|null}
 */
class SecretsFile {

	public const SCHEMA_VERSION           = 2;
	public const CREDENTIALS              = 'credentials';
	public const WEBHOOKS                 = 'webhooks';
	public const SITE_ORIGIN              = 'site_origin';
	public const CONSTANT_PROFILE         = 'constant';
	private const MATERIAL_TAG_LABEL      = 'ran-booster-credential-material-tag-v1';
	private const MIN_SHARED_TOKEN_BYTES  = 32;
	private const MAX_SHARED_TOKEN_BYTES  = 256;
	public const DEFAULT_WEBHOOK_PROFILES = 16;
	public const MAXIMUM_WEBHOOK_PROFILES = 64;

	private ?string $path;

	/** @var array<string, mixed>|null */
	private ?array $constants;
	private ProviderSecretPolicyCatalog $provider_policies;
	private SecretsRuntimeAvailability $availability;
	private SecretsDocumentCodec $documents;
	private EncryptedSecretsStore $store;

	/** @var array<string, array<string, array<string, mixed>>> */
	private array $temporary_credentials = array();

	/**
	 * @param string|null                      $path              Absolute encrypted sidecar path. Null reads the encrypted-path constant.
	 * @param array<string, mixed>|null        $constants         Test-only constant values. Null reads PHP constants.
	 * @param ProviderSecretPolicyCatalog|null $provider_policies Registered provider-owned secret policies.
	 */
	public function __construct(
		?string $path = null,
		#[\SensitiveParameter] ?array $constants = null,
		?ProviderSecretPolicyCatalog $provider_policies = null,
		?SiteKeyStore $key_store = null,
		?EncryptedSecretsEnvelopeCodec $codec = null,
		?PrivateLocationCandidateResolver $location_resolver = null,
		?SecretsRuntimeAvailability $availability = null
	) {
		$configured              = null === $path ? PosixLockedFile::configured_secrets_file_path() : $path;
		$this->path              = is_string( $configured ) ? $configured : null;
		$this->constants         = $constants;
		$this->provider_policies = $provider_policies ?? new ProviderSecretPolicyCatalog();
		$this->availability      = $availability ?? new SecretsRuntimeAvailability();
		$this->documents         = new SecretsDocumentCodec( $this->constants, $this->provider_policies );
		$this->store             = new EncryptedSecretsStore(
			$this->path,
			null === $path,
			$key_store ?? new SiteKeyStore(),
			$codec ?? new EncryptedSecretsEnvelopeCodec(),
			$location_resolver ?? new PrivateLocationCandidateResolver(),
			$this->availability,
			$this->documents,
			$this->change_permissions( ... ),
			$this->replace_file( ... ),
			$this->remove_file( ... ),
			$this->write_handle( ... ),
			$this->effective_user_id( ... )
		);
	}

	/** @param array<string, mixed>|null $constants */
	public static function webhook_profile_limit( #[\SensitiveParameter] ?array $constants = null ): int {
		$name  = 'RAN_BOOSTER_MAX_WEBHOOK_SECRETS';
		$limit = null === $constants ? ( defined( $name ) ? constant( $name ) : null ) : ( $constants[ $name ] ?? null );

		return is_int( $limit ) && $limit >= self::DEFAULT_WEBHOOK_PROFILES && $limit <= self::MAXIMUM_WEBHOOK_PROFILES
			? $limit
			: self::DEFAULT_WEBHOOK_PROFILES;
	}

	public function credentials_for( ProviderCode|string $provider ): ProviderCredentialStore {
		$provider = $provider instanceof ProviderCode ? $provider : ProviderCode::parse( $provider );

		return new BoundProviderCredentialStore( $this, $provider, $this->provider_policies );
	}

	public function verify_and_secure(): bool {
		return $this->store->verify_and_secure();
	}

	public function assert_managed_storage_ready(): void {
		$this->store->assert_managed_storage_ready();
	}

	public function recovery_credentials_fit_at( string $path ): bool {
		$document = $this->store->with_path( $path )->file_document();
		try {
			$this->documents->assert_recovery_credential_fitness( $document );

			return true;
		} catch ( \Throwable ) {
			return false;
		}
	}

	public function can_reset_orphaned_key_at( string $expected_path ): bool {
		return $this->store->can_reset_orphaned_key_at( $expected_path );
	}

	public function can_recover_from_missing_ciphertext_at( string $expected_path ): bool {
		return $this->store->can_recover_from_missing_ciphertext_at( $expected_path );
	}

	public function reset_orphaned_key_at( string $expected_path ): void {
		$this->store->reset_orphaned_key_at( $expected_path );
	}

	public function can_reset_orphaned_ciphertext_at( string $expected_path ): bool {
		return $this->store->can_reset_orphaned_ciphertext_at( $expected_path );
	}

	public function reset_orphaned_ciphertext_at( string $expected_path ): void {
		$this->store->reset_orphaned_ciphertext_at( $expected_path );
	}

	/**
	 * @param bool|null $site_origin_mismatch Set true only when a recorded site_origin differs from this site's normalized address.
	 * @param-out bool  $site_origin_mismatch
	 */
	public function has_healthy_managed_storage( ?bool &$site_origin_mismatch = null ): bool {
		return $this->store->has_healthy_managed_storage( $site_origin_mismatch );
	}

	/**
	 * Record the current normalized site address in existing managed storage after explicit administrator confirmation.
	 *
	 * @throws SecretsStorageUnavailable When the current site address cannot be resolved or storage is unavailable.
	 */
	public function confirm_site_origin(): bool {
		$origin = GeneralPreferenceStore::site_address();
		if ( '' === $origin ) {
			throw new SecretsStorageUnavailable( 'The current site address could not be determined.' );
		}

		return $this->store->confirm_site_origin( $origin );
	}

	/** Report whether a site encryption key already exists in the database without mutating storage. */
	public function has_site_key(): bool {
		return $this->store->has_site_key();
	}

	/**
	 * Report whether encrypted sidecar storage is blocked by the PHP/WordPress runtime (missing Sodium or multisite).
	 *
	 * @internal Used by Core admin presenters to keep storage-unavailable notices visible while surfacing read-only constants.
	 */
	public function is_runtime_unavailable(): bool {
		return ! $this->availability->is_available();
	}

	/**
	 * Return display-safe persisted credential profiles for one provider.
	 *
	 * When the encrypted-storage runtime is unavailable, returns only the valid
	 * read-only constant profile (if any) without reading encrypted file records.
	 *
	 * @return array<string, CredentialProfile>
	 */
	public function credential_profiles( ProviderCode|string $provider ): array {
		return $this->project_credential_profiles( $provider, false );
	}

	/**
	 * Return only the display-safe constant credential profile for one provider without touching encrypted storage.
	 *
	 * @internal Used by Core admin presenters and pickers when encrypted sidecar storage is unavailable.
	 * @return CredentialProfile|null
	 */
	public function constant_credential_profile( ProviderCode|string $provider ): ?array {
		$constant = $this->inspect_constant_credential_if_registered( $provider )['credential'];

		return null === $constant
			? null
			: $this->format_credential_profiles( array( self::CONSTANT_PROFILE => $constant ) )[ self::CONSTANT_PROFILE ];
	}

	/**
	 * Return a display-safe validation message and validated constant name(s) when a provider's deployment credential constant is invalid, or null when absent or valid.
	 *
	 * Never reads encrypted sidecar storage or surfaces raw constant values.
	 *
	 * @return array{message: string, constant_names: list<string>}|null
	 */
	public function invalid_constant_credential( ProviderCode|string $provider ): ?array {
		$inspected = $this->inspect_constant_credential_if_registered( $provider );
		if ( null === $inspected['error'] ) {
			return null;
		}

		return array(
			'message'        => $inspected['error'],
			'constant_names' => $inspected['constant_names'],
		);
	}

	/**
	 * Format the translated wp-config.php remediation sentence for an invalid deployment credential constant.
	 *
	 * @param list<string> $constant_names Validated RAN_BOOSTER_* constant names.
	 */
	public static function invalid_constant_remediation( array $constant_names ): string {
		if ( array() === $constant_names ) {
			return __( 'Fix or remove the provider credential constant in wp-config.php, or use a saved credential instead.', 'ran-booster' );
		}

		return sprintf(
			/* translators: %s: comma-separated PHP constant name(s) defined in wp-config.php. */
			__( 'Fix or remove %s in wp-config.php, or use a saved credential instead.', 'ran-booster' ),
			implode( ', ', $constant_names )
		);
	}

	/**
	 * Return display-safe credential profiles for one provider including active in-memory temporary credentials.
	 *
	 * @internal Used by BoundProviderCredentialStore so providers can resolve temporary-credential host metadata.
	 * @return array<string, CredentialProfile>
	 */
	public function credential_profiles_including_temporary( ProviderCode|string $provider ): array {
		return $this->project_credential_profiles( $provider, true );
	}

	/** @return array<string, CredentialProfile> */
	private function project_credential_profiles( ProviderCode|string $provider, bool $include_temporary ): array {
		$records = array();
		if ( ! $this->availability->is_available() ) {
			$constant = $this->inspect_constant_credential_if_registered( $provider )['credential'];
			if ( null !== $constant ) {
				$records[ self::CONSTANT_PROFILE ] = $constant;
			}

			return $this->format_credential_profiles( $records );
		}

		$provider_code = $this->documents->provider_value( $provider );
		$policy        = $this->provider_policies->credential_policy( $provider );
		$constant      = $this->documents->inspect_constant_credential( $provider_code, $policy )['credential'];
		if ( null !== $constant ) {
			$records[ self::CONSTANT_PROFILE ] = $constant;
		}
		foreach ( $this->file_document()[ self::CREDENTIALS ][ $provider_code ] ?? array() as $id => $record ) {
			$runtime = $this->documents->runtime_credential_record( $provider_code, $id, $record );
			if ( ! $this->documents->credential_destroyed( $runtime ) ) {
				$records[ $id ] = $runtime;
			}
		}
		if ( $include_temporary ) {
			foreach ( $this->temporary_credentials[ $provider_code ] ?? array() as $id => $record ) {
				$records[ $id ] = $record;
			}
		}

		return $this->format_credential_profiles( $records );
	}

	/**
	 * @param array<string, array<string, mixed>> $records
	 * @return array<string, CredentialProfile>
	 */
	private function format_credential_profiles( #[\SensitiveParameter] array $records ): array {
		$profiles = array();
		foreach ( $records as $id => $record ) {
			$source          = in_array( $record['source'], array( 'constant', 'file', 'temporary' ), true ) ? $record['source'] : 'file';
			$profiles[ $id ] = array(
				'id'            => $id,
				'provider'      => is_string( $record['provider'] ?? null ) ? $record['provider'] : '',
				'label'         => is_string( $record['label'] ?? null ) ? $record['label'] : '',
				'kind'          => is_string( $record['kind'] ?? null ) ? $record['kind'] : '',
				'configuration' => is_array( $record['configuration'] ) ? $record['configuration'] : array(),
				'source'        => $source,
				'immutable'     => (bool) $record['immutable'],
				'configured'    => true,
				'self_destruct' => (bool) ( $record['self_destruct'] ?? false ),
				'destroy_on'    => is_string( $record['destroy_on'] ?? null ) ? $record['destroy_on'] : null,
			);
		}

		return $profiles;
	}

	/** @return ConstantCredential|null */
	private function constant_credential_if_registered( ProviderCode|string $provider ): ?array {
		$policy = $this->registered_credential_policy( $provider );

		return null === $policy
			? null
			: $this->documents->constant_credential( $this->documents->provider_value( $provider ), $policy );
	}

	/** @return array{credential: ConstantCredential|null, error: string|null, constant_names: list<string>} */
	private function inspect_constant_credential_if_registered( ProviderCode|string $provider ): array {
		$policy = $this->registered_credential_policy( $provider );
		if ( null === $policy ) {
			return array(
				'credential'     => null,
				'error'          => null,
				'constant_names' => array(),
			);
		}

		return $this->documents->inspect_constant_credential( $this->documents->provider_value( $provider ), $policy );
	}

	private function registered_credential_policy( ProviderCode|string $provider ): ?ProviderCredentialPolicy {
		try {
			return $this->provider_policies->find_credential_policy( $provider );
		} catch ( RuntimeException ) {
			return null;
		}
	}

	/**
	 * Report stored file-backed credential IDs for one provider that fail current-policy canonical revalidation.
	 *
	 * Reads encrypted storage once without returning secret material; returned IDs must be
	 * reviewed and re-saved before export.
	 *
	 * @return list<string>
	 */
	public function non_canonical_credential_ids( ProviderCode|string $provider ): array {
		if ( ! $this->availability->is_available() ) {
			return array();
		}

		$provider_code = $this->documents->provider_value( $provider );
		$non_canonical = array();
		foreach ( $this->file_document()[ self::CREDENTIALS ][ $provider_code ] ?? array() as $id => $record ) {
			if ( $this->documents->credential_destroyed( $record ) ) {
				continue;
			}
			try {
				$this->documents->revalidate_stored_credential( $provider_code, $record );
			} catch ( \Throwable ) {
				$non_canonical[] = $id;
			}
		}

		return $non_canonical;
	}

	/** Report whether a usable credential is available for the requested ID (or deployment constant when null), failing closed on invalid constants. */
	public function has_available_credential( ProviderCode|string $provider, ?string $id = null ): bool {
		$normalized_id = null !== $id ? trim( $id ) : '';
		if ( '' === $normalized_id || self::CONSTANT_PROFILE === $normalized_id ) {
			if ( ! $this->availability->is_available() ) {
				if ( self::CONSTANT_PROFILE === $normalized_id ) {
					return null !== $this->documents->inspect_constant_credential( $this->documents->provider_value( $provider ), $this->provider_policies->credential_policy( $provider ) )['credential'];
				}
				$policy = $this->registered_credential_policy( $provider );
				if ( null !== $policy ) {
					$inspected = $this->documents->inspect_constant_credential( $this->documents->provider_value( $provider ), $policy );
					if ( null !== $inspected['credential'] ) {
						return true;
					}
					if ( null !== $inspected['error'] ) {
						return false;
					}
				}
				$this->store->assert_available();
			}

			return null !== $this->documents->inspect_constant_credential( $this->documents->provider_value( $provider ), $this->provider_policies->credential_policy( $provider ) )['credential'];
		}

		return null !== $this->credential_material( $provider, $id );
	}

	/**
	 * Resolve secret-bearing credential material by explicit ID, or only the configured deployment constant when ID is null.
	 *
	 * @return array<string, mixed>|null
	 */
	public function credential_material( ProviderCode|string $provider, ?string $id = null ): ?array {
		$normalized_id = null !== $id ? trim( $id ) : '';
		if ( ! $this->availability->is_available() ) {
			if ( self::CONSTANT_PROFILE === $normalized_id ) {
				$provider_code = $this->documents->provider_value( $provider );

				return $this->documents->constant_credential( $provider_code, $this->provider_policies->credential_policy( $provider ) );
			}
			if ( '' === $normalized_id ) {
				$constant = $this->constant_credential_if_registered( $provider );
				if ( null !== $constant ) {
					return $constant;
				}
			}

			$this->store->assert_available();
		}

		$provider_code = $this->documents->provider_value( $provider );
		if ( '' === $normalized_id || self::CONSTANT_PROFILE === $normalized_id ) {
			return $this->documents->constant_credential( $provider_code, $this->provider_policies->credential_policy( $provider ) );
		}

		if ( isset( $this->temporary_credentials[ $provider_code ][ $normalized_id ] ) ) {
			return $this->temporary_credentials[ $provider_code ][ $normalized_id ];
		}

		$record = $this->file_document()[ self::CREDENTIALS ][ $provider_code ][ $normalized_id ] ?? null;
		if ( ! is_array( $record ) || $this->documents->credential_destroyed( $this->documents->runtime_credential_record( $provider_code, $normalized_id, $record ) ) ) {
			return null;
		}

		return $this->documents->runtime_credential_record(
			$provider_code,
			$normalized_id,
			$this->documents->revalidate_stored_credential( $provider_code, $record )
		);
	}

	/**
	 * @template TResult
	 * @param array<string, mixed>      $metadata
	 * @param callable(string): TResult $operation
	 * @return TResult
	 */
	public function with_temporary_credential(
		ProviderCode|string $provider,
		#[\SensitiveParameter] array $metadata,
		#[\SensitiveParameter] string $secret,
		#[\SensitiveParameter] callable $operation
	): mixed {
		$this->store->assert_available();
		$provider_code = $this->documents->provider_value( $provider );
		$id            = 'tmp_' . bin2hex( random_bytes( 16 ) );
		$record        = $this->documents->validate_credential( $provider_code, $metadata, $secret, true );

		$this->temporary_credentials[ $provider_code ][ $id ] = array(
			'id'            => $id,
			'provider'      => $provider_code,
			'label'         => $record['label'],
			'kind'          => $record['kind'],
			'configuration' => $record['configuration'],
			'secret'        => $record['secret'],
			'source'        => 'temporary',
			'immutable'     => true,
		);

		try {
			return $operation( $id );
		} finally {
			unset( $this->temporary_credentials[ $provider_code ][ $id ] );
			if ( array() === $this->temporary_credentials[ $provider_code ] ) {
				unset( $this->temporary_credentials[ $provider_code ] );
			}
		}
	}

	/** @return list<string> */
	public function import_credentials_if_absent(
		#[\SensitiveParameter] PackageBlueprint $blueprint,
		#[\SensitiveParameter] BlueprintCredential ...$credentials
	): array {
		if ( array() === $credentials ) {
			return array();
		}
		$this->store->assert_available();
		$records = ( new PortableCredentialProjector( $this->documents ) )->project( $blueprint, $credentials );

		return $this->mutate(
			static function ( #[\SensitiveParameter] array $document ) use ( $records ): array {
				$changed = false;
				$ids     = array();
				foreach ( $records as $entry ) {
					$existing = $document[ self::CREDENTIALS ][ $entry['provider'] ][ $entry['id'] ] ?? null;
					if ( null === $existing ) {
						$document[ self::CREDENTIALS ][ $entry['provider'] ][ $entry['id'] ] = $entry['record'] + array( 'material_tag' => SecretsDocumentCodec::new_material_tag() );
						$changed = true;
					} elseif ( array_diff_key( $existing, array( 'material_tag' => true ) ) !== $entry['record'] ) {
						throw new RuntimeException( 'A portability credential conflicts with an existing target credential.' );
					}
					$ids[] = $entry['id'];
				}

				return array( $document, $ids, $changed );
			}
		);
	}

	/**
	 * Persist a provider credential record, optionally requiring an existing editable record.
	 *
	 * Refuses to retain secret material from a record past its self-destruct date or whenever
	 * any host-determining configuration field changes, and re-validates retained secrets
	 * against the provider format policy whenever the credential kind changes; supplying a
	 * fresh secret replaces the record while preserving its profile ID.
	 *
	 * @param array<string, mixed> $metadata
	 * @throws InvalidCredentialInput When secret retention is refused because a host-determining field changed or validation rejects input.
	 * @throws RuntimeException When storage is unavailable, the record is missing/destroyed, or concurrent writes conflict.
	 */
	public function save_credential(
		ProviderCode|string $provider,
		?string $id,
		#[\SensitiveParameter] array $metadata,
		#[\SensitiveParameter] ?string $secret,
		bool $submitted = false,
		bool $require_existing = false
	): string {
		$this->store->assert_available();
		$provider_code = $this->documents->provider_value( $provider );
		if ( $require_existing && null === $id ) {
			throw new RuntimeException( 'The saved repository credential is no longer available to replace.' );
		}
		$id       = $this->documents->writable_id( $id, 'cred' );
		$existing = $this->file_document()[ self::CREDENTIALS ][ $provider_code ][ $id ] ?? null;
		if ( $require_existing && ! is_array( $existing ) ) {
			throw new RuntimeException( 'The saved repository credential is no longer available to replace.' );
		}
		$retain_secret = null === $secret || '' === $secret;
		if ( $retain_secret && is_array( $existing ) ) {
			if ( $this->documents->credential_destroyed( $existing ) ) {
				throw new RuntimeException( 'A destroyed repository credential secret cannot be retained.' );
			}
			$secret = $existing['secret'];
			if ( ! array_key_exists( 'provider_destroy_on', $metadata ) && isset( $existing['provider_destroy_on'] ) ) {
				$metadata['provider_destroy_on'] = $existing['provider_destroy_on'];
			}
		}
		$submitted_kind = is_string( $metadata['kind'] ?? null ) ? trim( $metadata['kind'] ) : '';
		$kind_changed   = is_array( $existing ) && $existing['kind'] !== $submitted_kind;
		$record         = $this->documents->validate_credential( $provider_code, $metadata, $secret, $submitted && ( ! $retain_secret || $kind_changed ) );
		if ( $retain_secret && is_array( $existing ) && $this->host_determining_fields_changed( $provider_code, $existing, $record ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed administrator-safe copy verified by InvalidCredentialInput.
			throw new InvalidCredentialInput( InvalidCredentialInput::INVALID_CONFIGURATION, 'Enter the credential secret again when changing a host setting.' );
		}
		$record['material_tag'] = $retain_secret && is_string( $existing['material_tag'] ?? null ) ? $existing['material_tag'] : SecretsDocumentCodec::new_material_tag();

		return $this->mutate(
			function ( #[\SensitiveParameter] array $document ) use ( $provider_code, $id, $record, $existing, $retain_secret ): array {
				if ( ( $document[ self::CREDENTIALS ][ $provider_code ][ $id ] ?? null ) !== $existing ) {
					throw new RuntimeException( 'Credential material changed while it was being validated.' );
				}
				if ( $retain_secret && is_array( $existing ) && $this->documents->credential_destroyed( $existing ) ) {
					throw new RuntimeException( 'A destroyed repository credential secret cannot be retained.' );
				}
				$document[ self::CREDENTIALS ][ $provider_code ][ $id ] = $record;

				return array( $document, $id );
			}
		);
	}

	/**
	 * @param StoredCredential $existing
	 * @param StoredCredential $record
	 */
	private function host_determining_fields_changed( string $provider_code, #[\SensitiveParameter] array $existing, #[\SensitiveParameter] array $record ): bool {
		$existing_keys = $this->provider_policies->host_determining_fields( $provider_code, $existing['kind'] );
		$record_keys   = $this->provider_policies->host_determining_fields( $provider_code, $record['kind'] );
		if ( null === $existing_keys || null === $record_keys ) {
			return $existing['kind'] !== $record['kind'] || $existing['configuration'] !== $record['configuration'];
		}
		if ( $existing_keys !== $record_keys ) {
			return true;
		}
		if ( $existing['kind'] !== $record['kind'] && array() !== $record_keys ) {
			return true;
		}
		foreach ( $record_keys as $key ) {
			$had_key = array_key_exists( $key, $existing['configuration'] );
			$has_key = array_key_exists( $key, $record['configuration'] );
			if ( $had_key !== $has_key || ( $had_key && $existing['configuration'][ $key ] !== $record['configuration'][ $key ] ) ) {
				return true;
			}
		}

		return false;
	}

	public function delete_credential( ProviderCode|string $provider, string $id ): bool {
		return $this->delete_record( self::CREDENTIALS, $provider, $id );
	}

	public function credential_material_tag( ProviderCode|string $provider, string $id ): ?string {
		$provider_code = $this->documents->provider_value( $provider );
		if ( self::CONSTANT_PROFILE === $id ) {
			$record = $this->documents->inspect_constant_credential( $provider_code, $this->provider_policies->credential_policy( $provider ) )['credential'];
			$key    = hash_hmac( 'sha256', self::MATERIAL_TAG_LABEL, wp_salt( 'auth' ), true );

			return null === $record ? null : substr( hash_hmac( 'sha256', $provider_code . "\0" . $record['secret'], $key ), 0, 32 );
		}
		$this->documents->assert_writable_id( $id );
		$tag = $this->file_document()[ self::CREDENTIALS ][ $provider_code ][ $id ]['material_tag'] ?? null;

		return is_string( $tag ) ? $tag : null;
	}

	public function record_credential_provider_expiry( ProviderCode|string $provider, string $id, string $expires_on, string $material_tag ): bool {
		$this->store->assert_available();
		$provider_code = $this->documents->provider_value( $provider );
		$this->documents->assert_writable_id( $id );
		$this->documents->require_date( $expires_on, 'Credential provider expiry' );

		return $this->mutate(
			static function ( #[\SensitiveParameter] array $document ) use ( $provider_code, $id, $expires_on, $material_tag ): array {
				$record = $document[ self::CREDENTIALS ][ $provider_code ][ $id ] ?? null;
				if ( ! is_array( $record ) || ! isset( $record['material_tag'] ) || ! hash_equals( $record['material_tag'], $material_tag ) ) {
					return array( $document, false, false );
				}
				$current = $record['provider_destroy_on'] ?? null;
				if ( empty( $record['self_destruct'] ) || ( null !== $current && $current <= $expires_on ) ) {
					return array( $document, true, false );
				}
				$record['provider_destroy_on']                          = $expires_on;
				$document[ self::CREDENTIALS ][ $provider_code ][ $id ] = $record;

				return array( $document, true );
			},
			false
		);
	}

	/** @return array<string, list<string>> */
	public function purge_expired_credentials(): array {
		$this->store->assert_available();
		$has_expired = false;
		foreach ( $this->file_document()[ self::CREDENTIALS ] as $records ) {
			foreach ( $records as $record ) {
				if ( $this->documents->credential_destroyed( $record ) ) {
					$has_expired = true;
					break 2;
				}
			}
		}
		if ( ! $has_expired ) {
			return array();
		}

		return $this->mutate(
			function ( #[\SensitiveParameter] array $document ): array {
				$removed = array();
				foreach ( $document[ self::CREDENTIALS ] as $provider => &$records ) {
					foreach ( $records as $id => $record ) {
						if ( $this->documents->credential_destroyed( $record ) ) {
							unset( $records[ $id ] );
							$removed[ $provider ][] = $id;
						}
					}
					$this->remove_empty_provider( $document[ self::CREDENTIALS ], $provider );
				}
				unset( $records );

				return array( $document, $removed, array() !== $removed );
			},
			false
		);
	}

	/** @return array<string, array<string, mixed>> */
	public function webhook_profiles( ProviderCode|string $provider ): array {
		if ( ! $this->availability->is_available() ) {
			return array();
		}

		$provider_code = $this->documents->provider_value( $provider );
		$this->provider_policies->webhook_policy( $provider );
		$profiles = array();
		foreach ( $this->file_document()[ self::WEBHOOKS ][ $provider_code ] ?? array() as $id => $record ) {
			$profiles[ $id ] = array(
				'id'           => $id,
				'provider'     => $provider_code,
				'label'        => $record['label'],
				'scope'        => $record['scope'],
				'target'       => $record['target'],
				'authority_id' => $record['authority_id'] ?? '',
				'revision'     => $record['revision'] ?? 1,
				'origin'       => $record['origin'] ?? 'manual',
				'source'       => 'file',
				'immutable'    => false,
				'configured'   => true,
			);
		}

		return $profiles;
	}

	/** @return array<string, array<string, mixed>> */
	public function webhook_materials( ProviderCode|string $provider, bool $intake = false ): array {
		$this->store->assert_available();
		$this->provider_policies->webhook_policy( $provider );
		$provider_code = $this->documents->provider_value( $provider );
		$stored        = $this->file_document()[ self::WEBHOOKS ][ $provider_code ] ?? array();
		$limit         = self::webhook_profile_limit( $this->constants );
		if ( $intake && count( $stored ) > $limit ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Closed reason maps to fixed administrator-safe copy.
			throw new InvalidWebhookInput( InvalidWebhookInput::CAPACITY, $limit );
		}

		$records = array();
		foreach ( $stored as $id => $record ) {
			$record         = $this->documents->revalidate_stored_webhook( $provider_code, $record );
			$records[ $id ] = array(
				'id'           => $id,
				'provider'     => $provider_code,
				'label'        => $record['label'],
				'scope'        => $record['scope'],
				'target'       => $record['target'],
				'authority_id' => $record['authority_id'] ?? '',
				'revision'     => $record['revision'],
				'origin'       => $record['origin'],
				'secret'       => $record['secret'],
				'source'       => 'file',
				'immutable'    => false,
			);
		}

		return $records;
	}

	/**
	 * Persist a provider webhook secret record, enforcing Core verification-scheme secret bounds before writing.
	 *
	 * @param array<string, mixed> $metadata
	 * @throws InvalidWebhookInput When the target, secret encoding or bounds, duplicate target, or capacity policy rejects the input.
	 * @throws RuntimeException    When storage is unavailable, immutable metadata changes, or concurrent writes conflict.
	 */
	public function save_webhook(
		ProviderCode|string $provider,
		?string $id,
		#[\SensitiveParameter] array $metadata,
		#[\SensitiveParameter] ?string $secret,
		?bool &$value_changed = null
	): string {
		$value_changed = false;
		$this->store->assert_available();
		$provider_code = $this->documents->provider_value( $provider );
		$id            = $this->documents->writable_id( $id, 'wh' );
		$existing      = $this->file_document()[ self::WEBHOOKS ][ $provider_code ][ $id ] ?? null;
		if ( ( null === $secret || '' === $secret ) && is_array( $existing ) ) {
			$secret = $existing['secret'];
		}
		$this->assert_webhook_secret_scheme_encoding( $provider_code, $secret ?? '' );
		$record = $this->documents->validate_webhook( $provider_code, $metadata, $secret, true );
		if ( ! is_string( $secret ) || ! hash_equals( $secret, $record['secret'] ) ) {
			$this->assert_webhook_secret_scheme_encoding( $provider_code, $record['secret'] );
		}
		if ( is_array( $existing ) ) {
			foreach ( array( 'scope', 'target', 'authority_id', 'origin' ) as $immutable ) {
				if ( ! hash_equals( (string) $existing[ $immutable ], (string) $record[ $immutable ] ) ) {
					throw new RuntimeException( 'Webhook secret scope, target, authority and origin are immutable.' );
				}
			}
			$record['revision'] = hash_equals( (string) $existing['secret'], (string) $record['secret'] )
				? (int) $existing['revision']
				: (int) $existing['revision'] + 1;
		}

		$saved_id      = $this->mutate(
			function ( #[\SensitiveParameter] array $document ) use ( $provider_code, $id, $record, $existing ): array {
				if ( ( $document[ self::WEBHOOKS ][ $provider_code ][ $id ] ?? null ) !== $existing ) {
					throw new RuntimeException( 'Webhook material changed while it was being validated.' );
				}
				$records = $document[ self::WEBHOOKS ][ $provider_code ] ?? array();
				$limit   = self::webhook_profile_limit( $this->constants );
				if ( null === $existing && count( $records ) >= $limit ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Closed reason maps to fixed administrator-safe copy.
					throw new InvalidWebhookInput( InvalidWebhookInput::CAPACITY, $limit );
				}
				$records[ $id ] = $record;
				$this->documents->assert_webhook_collection( $records, true );
				$document[ self::WEBHOOKS ][ $provider_code ] = $records;

				return array( $document, $id );
			}
		);
		$value_changed = is_array( $existing ) && $record['revision'] !== (int) $existing['revision'];

		return $saved_id;
	}

	private function assert_webhook_secret_scheme_encoding( string $provider_code, #[\SensitiveParameter] string $secret ): void {
		$policy = $this->provider_policies->find_webhook_policy( $provider_code );
		if ( ! $policy instanceof WebhookVerificationSchemePolicy ) {
			return;
		}

		try {
			$scheme = $policy->get_verification_scheme();
		} catch ( \Throwable ) {
			throw new RuntimeException( 'Provider webhook material could not be validated.' );
		}

		$is_invalid = match ( $scheme ) {
			WebhookVerificationSchemePolicy::STANDARD_WEBHOOKS => null === SignedWebhookVerifier::decode_standard_webhooks_secret( $secret ),
			WebhookVerificationSchemePolicy::SHARED_TOKEN      => '' === trim( $secret )
				|| strlen( $secret ) < self::MIN_SHARED_TOKEN_BYTES
				|| strlen( $secret ) > self::MAX_SHARED_TOKEN_BYTES
				|| 1 === preg_match( '/[\x00-\x1F\x7F]/', $secret ),
			default                                            => false,
		};

		if ( $is_invalid ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Closed reason maps to fixed administrator-safe copy.
			throw new InvalidWebhookInput( InvalidWebhookInput::INVALID_SECRET );
		}
	}

	public function delete_webhook( ProviderCode|string $provider, string $id ): bool {
		return $this->delete_record( self::WEBHOOKS, $provider, $id );
	}

	/** @internal Core operation recovery only. */
	public function delete_webhook_if_revision( ProviderCode|string $provider, string $id, int $expected_revision ): bool {
		if ( $expected_revision < 1 ) {
			$this->store->assert_available();
			$this->documents->provider_value( $provider );
			$this->documents->assert_writable_id( $id );
			throw new RuntimeException( 'Webhook secret revision must be positive.' );
		}

		return $this->delete_record(
			self::WEBHOOKS,
			$provider,
			$id,
			static fn ( #[\SensitiveParameter] array $record ): bool => is_int( $record['revision'] ?? null ) && $record['revision'] === $expected_revision
		);
	}

	public function path(): ?string {
		return $this->path;
	}

	/** @internal Bind to a path just provisioned and verified by SecretsStorageProvisioner in this request. */
	public function bind_provisioned_path( string $path ): void {
		if ( null !== $this->path || ! PosixLockedFile::is_absolute_canonical_path( $path ) ) {
			throw new SecretsStorageUnavailable( 'The encrypted Booster secrets path cannot be reassigned.' );
		}
		$this->path  = $path;
		$this->store = $this->store->with_path( $path );
	}

	public function assert_managed_storage_deletable(): void {
		$this->store->assert_managed_storage_deletable();
	}

	/**
	 * Delete this site's Booster-managed secrets files, key and temporary files; optionally removes its empty automatic .ran-booster/ leaf and root.
	 */
	public function delete_managed_storage( bool $remove_automatic_storage = false ): void {
		$this->store->delete_managed_storage( $remove_automatic_storage );
	}

	/** @internal Prove that neither managed entry is present before reporting absence. */
	public static function managed_files_are_absent( string $path ): bool {
		return EncryptedSecretsStore::managed_files_are_absent( $path );
	}

	/**
	 * @param self::CREDENTIALS|self::WEBHOOKS            $collection
	 * @param (callable(array<string, mixed>): bool)|null $guard
	 */
	private function delete_record( string $collection, ProviderCode|string $provider, string $id, ?callable $guard = null ): bool {
		$this->store->assert_available();
		$provider_code = $this->documents->provider_value( $provider );
		$this->documents->assert_writable_id( $id );

		return $this->mutate(
			function ( #[\SensitiveParameter] array $document ) use ( $collection, $provider_code, $id, $guard ): array {
				$removed = self::CREDENTIALS === $collection
					? $this->remove_provider_entry( $document[ self::CREDENTIALS ], $provider_code, $id, $guard )
					: $this->remove_provider_entry( $document[ self::WEBHOOKS ], $provider_code, $id, $guard );

				return array( $document, $removed, $removed );
			}
		);
	}

	/**
	 * @template TRecord of array<string, mixed>
	 * @param array<string, array<string, TRecord>>       $providers
	 * @param (callable(array<string, mixed>): bool)|null $guard
	 */
	private function remove_provider_entry(
		#[\SensitiveParameter] array &$providers,
		string $provider,
		string $id,
		?callable $guard = null
	): bool {
		$record = $providers[ $provider ][ $id ] ?? null;
		if ( ! is_array( $record ) || ( null !== $guard && ! $guard( $record ) ) ) {
			return false;
		}
		unset( $providers[ $provider ][ $id ] );
		$this->remove_empty_provider( $providers, $provider );

		return true;
	}

	/**
	 * @template TResult
	 * @param callable(SecretsDocument): array{0: SecretsDocument, 1: TResult, 2?: bool} $mutation Mutation callback.
	 * @return TResult
	 */
	private function mutate( #[\SensitiveParameter] callable $mutation, bool $record_site_origin_if_missing = true ): mixed {
		return $this->store->mutate( $mutation, $record_site_origin_if_missing );
	}

	/** @return SecretsDocument */
	private function file_document(): array {
		return $this->store->file_document();
	}

	/**
	 * @template TRecord
	 * @param array<string, array<string, TRecord>> $providers
	 */
	private function remove_empty_provider( #[\SensitiveParameter] array &$providers, string $provider ): void {
		if ( isset( $providers[ $provider ] ) && array() === $providers[ $provider ] ) {
			unset( $providers[ $provider ] );
		}
	}

	protected function effective_user_id(): ?int {
		return function_exists( 'posix_geteuid' ) ? posix_geteuid() : null;
	}

	/** @param resource $handle */
	protected function write_handle( mixed $handle, #[\SensitiveParameter] string $contents ): int|false {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Write through the verified native handle so short writes and flush failures preserve the atomic replacement boundary.
		return fwrite( $handle, $contents );
	}

	protected function change_permissions( string $path, int $mode ): bool {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod, WordPress.PHP.NoSilencedErrors.Discouraged -- Set and verify native POSIX permission bits on the private file without leaking paths if raced.
		return @chmod( $path, $mode );
	}

	protected function replace_file( string $source, string $destination ): bool {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename, WordPress.PHP.NoSilencedErrors.Discouraged -- Same-directory native rename supplies the atomic replacement required by the verified local-file transaction without leaking paths if raced.
		return @rename( $source, $destination );
	}

	protected function remove_file( string $path ): bool {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink, WordPress.PHP.NoSilencedErrors.Discouraged -- Delete only the exact local storage entry after native identity checks without leaking paths if raced.
		return @unlink( $path );
	}
}
