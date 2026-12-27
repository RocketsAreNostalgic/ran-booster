<?php
/**
 * Provider-neutral sidecar secrets document codec and policy-delegated normalization boundary.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Secrets;

use JsonException;
use RAN\RepositoryProvider\InvalidCredentialInput;
use RAN\RepositoryProvider\InvalidProviderCode;
use RAN\RepositoryProvider\InvalidWebhookInput;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderCredentialPolicy;
use RAN\RepositoryProvider\ProviderSecretPolicyCatalog;
use RAN\UpdaterSupport\V1\FailureText;
use RuntimeException;

/**
 * Schema-v2 secrets document codec, canonicalizer, policy validator and constant overlay.
 *
 * @internal Core secrets document collaborator owned by SecretsFile.
 * @phpstan-type StoredCredential array{label:string,kind:string,configuration:array<array-key,mixed>,secret:string,self_destruct?:true,destroy_on?:string,provider_destroy_on?:string,material_tag?:string}
 * @phpstan-type StoredWebhook array{label:string,scope:string,target:string,authority_id:string,revision:positive-int,origin:'manual'|'assisted',secret:string}
 * @phpstan-type SecretsDocument array{schema_version:2,credentials:array<string,array<string,StoredCredential>>,webhooks:array<string,array<string,StoredWebhook>>,site_origin?:string}
 * @phpstan-type ConstantCredential array{id:'constant',provider:string,label:string,kind:string,configuration:array<array-key,mixed>,secret:string,source:'constant',immutable:true}
 * @phpstan-type FileCredential array{id:string,provider:string,label:string,kind:string,configuration:array<array-key,mixed>,secret:string,source:'file',immutable:false,self_destruct:bool,destroy_on:string|null}
 */
final class SecretsDocumentCodec {

	/** @param array<string, mixed>|null $constants */
	public function __construct(
		#[\SensitiveParameter] private readonly ?array $constants,
		private readonly ProviderSecretPolicyCatalog $provider_policies
	) {
	}

	public function provider_value( ProviderCode|string $provider ): string {
		try {
			return $provider instanceof ProviderCode ? $provider->value : ProviderCode::parse( $provider )->value;
		} catch ( InvalidProviderCode ) {
			throw new RuntimeException( 'Credential provider is not supported.' );
		}
	}

	/** @return SecretsDocument */
	public function empty_document(): array {
		return array(
			'schema_version'         => SecretsFile::SCHEMA_VERSION,
			SecretsFile::CREDENTIALS => array(),
			SecretsFile::WEBHOOKS    => array(),
		);
	}

	/** @return SecretsDocument */
	public function decode_canonical_plaintext( #[\SensitiveParameter] string $plaintext ): array {
		try {
			$document = json_decode( $plaintext, true, 16, JSON_THROW_ON_ERROR );
		} catch ( JsonException ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed pathless operator message and closed reason constant; escaped at the admin boundary.
			throw new SecretsStorageUnavailable( 'The encrypted Booster secrets payload is invalid.', SecretsStorageUnavailable::REASON_DOCUMENT_INVALID );
		}
		if ( ! is_array( $document ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed pathless operator message and closed reason constant; escaped at the admin boundary.
			throw new SecretsStorageUnavailable( 'The encrypted Booster secrets payload is invalid.', SecretsStorageUnavailable::REASON_DOCUMENT_INVALID );
		}

		try {
			$document = $this->validate_document( $document );
			if ( ! hash_equals( $this->encode_canonical( $document ), $plaintext ) ) {
				throw new SecretsStorageUnavailable( 'The encrypted Booster secrets payload is not canonical.', SecretsStorageUnavailable::REASON_DOCUMENT_INVALID );
			}
		} catch ( SecretsStorageUnavailable $failure ) {
			throw $failure;
		} catch ( \Throwable ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed pathless operator message and closed reason constant; escaped at the admin boundary.
			throw new SecretsStorageUnavailable( 'The encrypted Booster secrets payload is invalid.', SecretsStorageUnavailable::REASON_DOCUMENT_INVALID );
		}

		return $document;
	}

	/** @param array<string, mixed> $document */
	public function encode_canonical( #[\SensitiveParameter] array $document ): string {
		try {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- The encrypted document contract requires native throwing JSON encoding with exact unescaped canonical bytes.
			return json_encode(
				$document,
				JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
			) . "\n";
		} catch ( JsonException ) {
			throw new RuntimeException( 'The Booster secrets document could not be encoded.' );
		}
	}

	/**
	 * @param array<array-key, mixed> $raw
	 * @return SecretsDocument
	 */
	public function validate_document( #[\SensitiveParameter] array $raw ): array {
		$allowed = array( 'schema_version', SecretsFile::CREDENTIALS, SecretsFile::WEBHOOKS, SecretsFile::SITE_ORIGIN );
		if ( array() !== array_diff( array_keys( $raw ), $allowed ) ) {
			throw new RuntimeException( 'The Booster secrets file contains unsupported fields.' );
		}
		if ( ! isset( $raw['schema_version'] ) || SecretsFile::SCHEMA_VERSION !== $raw['schema_version'] ) {
			throw new RuntimeException( 'The Booster secrets file uses an unsupported schema version.' );
		}

		$candidate = array(
			'schema_version'         => SecretsFile::SCHEMA_VERSION,
			SecretsFile::CREDENTIALS => $raw[ SecretsFile::CREDENTIALS ] ?? array(),
			SecretsFile::WEBHOOKS    => $raw[ SecretsFile::WEBHOOKS ] ?? array(),
		);
		if ( array_key_exists( SecretsFile::SITE_ORIGIN, $raw ) ) {
			$candidate[ SecretsFile::SITE_ORIGIN ] = $raw[ SecretsFile::SITE_ORIGIN ];
		}
		$document = $this->validate_canonical_document( $candidate );
		if ( $document !== $raw ) {
			throw new RuntimeException( 'The Booster secrets file is not in canonical form.' );
		}

		return $document;
	}

	/**
	 * @param array<array-key, mixed> $document
	 * @return SecretsDocument
	 */
	public function validate_canonical_document( #[\SensitiveParameter] array $document ): array {
		if ( isset( $document['schema_version'] ) && SecretsFile::SCHEMA_VERSION !== $document['schema_version'] ) {
			throw new RuntimeException( 'The Booster secrets file uses an unsupported schema version.' );
		}

		$normalised = $this->empty_document();
		foreach ( array( SecretsFile::CREDENTIALS, SecretsFile::WEBHOOKS ) as $collection ) {
			$providers = $document[ $collection ] ?? array();
			if ( ! is_array( $providers ) ) {
				throw new RuntimeException( 'Provider secret collections must be records.' );
			}

			foreach ( $providers as $provider => $records ) {
				if ( ! is_string( $provider ) || ! is_array( $records ) ) {
					throw new RuntimeException( 'Provider secret records are malformed.' );
				}

				$provider = $this->provider_value( $provider );
				foreach ( $records as $id => $record ) {
					if ( ! is_string( $id ) || ! is_array( $record ) ) {
						throw new RuntimeException( 'A provider secret record is malformed.' );
					}

					$this->assert_writable_id( $id );
					if ( SecretsFile::CREDENTIALS === $collection ) {
						$normalised[ SecretsFile::CREDENTIALS ][ $provider ][ $id ] = $this->validate_stored_credential( $record );
					} else {
						$normalised[ SecretsFile::WEBHOOKS ][ $provider ][ $id ] = $this->validate_stored_webhook( $record );
					}
				}
				if ( SecretsFile::WEBHOOKS === $collection ) {
					ksort( $normalised[ SecretsFile::WEBHOOKS ][ $provider ], SORT_STRING );
					$this->assert_webhook_collection( $normalised[ SecretsFile::WEBHOOKS ][ $provider ] );
				} else {
					ksort( $normalised[ SecretsFile::CREDENTIALS ][ $provider ], SORT_STRING );
				}
			}
		}
		ksort( $normalised[ SecretsFile::CREDENTIALS ], SORT_STRING );
		ksort( $normalised[ SecretsFile::WEBHOOKS ], SORT_STRING );
		if ( array_key_exists( SecretsFile::SITE_ORIGIN, $document ) ) {
			$origin = $document[ SecretsFile::SITE_ORIGIN ];
			if ( ! is_string( $origin ) || ! self::is_valid_site_origin( $origin ) ) {
				throw new RuntimeException( 'The Booster secrets file contains an invalid site origin.' );
			}
			$normalised[ SecretsFile::SITE_ORIGIN ] = $origin;
		}

		return $normalised;
	}

	/** Whether a normalized site address satisfies the secrets document site_origin format and length bounds. */
	public static function is_valid_site_origin( string $origin ): bool {
		return '' !== $origin
			&& trim( $origin ) === $origin
			&& strlen( $origin ) <= 2048
			&& 1 !== preg_match( '/[\x00-\x1F\x7F]/', $origin );
	}

	/**
	 * Resolve and validate the provider's constant-backed credential overlay, failing closed on invalid input.
	 *
	 * @return ConstantCredential|null
	 * @throws InvalidCredentialInput When the provider policy rejects the configured constant shape or value.
	 * @throws RuntimeException       When constant resolution or normalization fails unexpectedly.
	 */
	public function constant_credential( string $provider, ProviderCredentialPolicy $policy ): ?array {
		try {
			$record = $policy->credential_from_constants( $this->declared_constants( $policy->get_constant_names() ) );
		} catch ( InvalidCredentialInput $failure ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Rebuild the closed failure so provider arguments never cross this boundary; InvalidCredentialInput screens the message through FailureText::display().
			throw new InvalidCredentialInput( $failure->reason, $failure->getMessage() );
		} catch ( \Throwable ) {
			throw new RuntimeException( 'Provider credential constants could not be validated.' );
		}
		if ( null === $record ) {
			return null;
		}

		$record = $this->validate_credential( $provider, $record, $record['secret'] ?? null );

		return array(
			'id'            => SecretsFile::CONSTANT_PROFILE,
			'provider'      => $provider,
			'label'         => $record['label'],
			'kind'          => $record['kind'],
			'configuration' => $record['configuration'],
			'secret'        => $record['secret'],
			'source'        => 'constant',
			'immutable'     => true,
		);
	}

	/**
	 * Inspect the provider's constant credential without throwing on invalid configuration, returning a FailureText-screened error and validated constant names when rejected.
	 *
	 * @return array{credential: ConstantCredential|null, error: string|null, constant_names: list<string>}
	 */
	public function inspect_constant_credential( string $provider, ProviderCredentialPolicy $policy ): array {
		$constant_names = $this->valid_constant_names( $policy );
		try {
			return array(
				'credential'     => $this->constant_credential( $provider, $policy ),
				'error'          => null,
				'constant_names' => $constant_names,
			);
		} catch ( InvalidCredentialInput $failure ) {
			$message = $failure->getMessage();

			return array(
				'credential'     => null,
				'error'          => FailureText::display( $message, 512 ) === $message
					? $message
					: 'Provider credential constants could not be validated.',
				'constant_names' => $constant_names,
			);
		} catch ( \Throwable ) {
			return array(
				'credential'     => null,
				'error'          => 'Provider credential constants could not be validated.',
				'constant_names' => $constant_names,
			);
		}
	}

	/** @return list<string> */
	private function valid_constant_names( ProviderCredentialPolicy $policy ): array {
		try {
			$declared = $policy->get_constant_names();
		} catch ( \Throwable ) {
			return array();
		}
		$names = array();
		foreach ( $declared as $name ) {
			if ( is_string( $name ) && 1 === preg_match( '/\ARAN_BOOSTER_[A-Z0-9_]{1,64}\z/D', $name ) ) {
				$names[ $name ] = true;
				if ( count( $names ) >= 8 ) {
					break;
				}
			}
		}

		return array_keys( $names );
	}

	/**
	 * @param StoredCredential $record
	 * @return FileCredential
	 */
	public function runtime_credential_record( string $provider, string $id, #[\SensitiveParameter] array $record ): array {
		return array(
			'id'            => $id,
			'provider'      => $provider,
			'label'         => $record['label'],
			'kind'          => $record['kind'],
			'configuration' => $record['configuration'],
			'secret'        => $record['secret'],
			'source'        => 'file',
			'immutable'     => false,
			'self_destruct' => $record['self_destruct'] ?? false,
			'destroy_on'    => $this->credential_destroy_on( $record ),
		);
	}

	/**
	 * @param array<string, mixed> $metadata
	 * @return StoredCredential
	 */
	public function validate_credential(
		string $provider,
		#[\SensitiveParameter] array $metadata,
		#[\SensitiveParameter] mixed $secret,
		bool $submitted = false
	): array {
		unset( $metadata['secret'] );
		$retention = $this->parse_self_destruct_fields( $metadata );
		unset( $metadata['self_destruct'], $metadata['destroy_on'], $metadata['provider_destroy_on'] );

		$policy = $this->provider_policies->find_credential_policy( $provider );
		try {
			$record = null !== $policy
				? $policy->normalize_credential( $metadata, $secret )
				: $metadata + array( 'secret' => $secret );
		} catch ( InvalidCredentialInput $failure ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Rebuild the closed failure so provider arguments never cross this boundary.
			throw new InvalidCredentialInput( $failure->reason, $failure->getMessage() );
		} catch ( \Throwable ) {
			throw new RuntimeException( 'Provider credential material could not be validated.' );
		}
		$this->assert_only_keys( $record, array( 'label', 'kind', 'configuration', 'secret' ), 'Provider credential policy returned unsupported fields.' );

		if ( ! is_array( $record['configuration'] ?? null ) ) {
			throw new RuntimeException( 'Provider credential policy returned an invalid record.' );
		}

		$validated = array(
			'label'         => $this->required_string( $record['label'] ?? null, 'Credential label' ),
			'kind'          => $this->required_string( $record['kind'] ?? null, 'Credential kind' ),
			'configuration' => $record['configuration'],
			'secret'        => $this->required_string( $record['secret'] ?? null, 'Credential secret' ),
		);
		if ( $submitted && null !== $policy ) {
			try {
				$policy->validate_submitted_credential(
					array(
						'label'         => $validated['label'],
						'kind'          => $validated['kind'],
						'configuration' => $validated['configuration'],
					),
					$validated['secret']
				);
			} catch ( InvalidCredentialInput $failure ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Rebuild the closed failure so provider arguments never cross this boundary.
				throw new InvalidCredentialInput( $failure->reason, $failure->getMessage() );
			} catch ( \Throwable ) {
				throw new RuntimeException( 'Provider credential material could not be validated.' );
			}
		}

		return $validated + $retention;
	}

	/**
	 * @param array<string, mixed> $metadata
	 * @return StoredWebhook
	 */
	public function validate_webhook(
		string $provider,
		#[\SensitiveParameter] array $metadata,
		#[\SensitiveParameter] mixed $secret,
		bool $submitted = false
	): array {
		$policy      = $this->provider_policies->find_webhook_policy( $provider );
		$policy_data = array_intersect_key(
			$metadata,
			array_flip( array( 'label', 'scope', 'target', 'authority_id' ) )
		);
		try {
			$record = null !== $policy
				? $policy->normalize_webhook( $policy_data, $secret )
				: $policy_data + array( 'secret' => $secret );
		} catch ( InvalidWebhookInput $failure ) {
			if ( $submitted ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Rebuild the closed failure so provider arguments never cross this boundary.
				throw new InvalidWebhookInput( $failure->reason, SecretsFile::webhook_profile_limit( $this->constants ) );
			}
			throw new RuntimeException( 'Provider webhook material could not be validated.' );
		} catch ( \Throwable ) {
			throw new RuntimeException( 'Provider webhook material could not be validated.' );
		}
		$this->assert_only_keys( $record, array( 'label', 'scope', 'target', 'authority_id', 'secret' ), 'Provider webhook policy returned unsupported fields.' );

		return $this->build_webhook_record( $record, $metadata['revision'] ?? 1, $metadata['origin'] ?? 'manual' );
	}

	/** @param array<string, StoredWebhook> $records */
	public function assert_webhook_collection( #[\SensitiveParameter] array $records, bool $submitted = false ): void {
		if ( count( $records ) > SecretsFile::MAXIMUM_WEBHOOK_PROFILES ) {
			throw new RuntimeException( 'A provider cannot store more than 64 webhook secrets.' );
		}

		$targets = array();
		foreach ( $records as $record ) {
			$scope = $this->webhook_scope( $record['scope'] ?? null );
			$key   = match ( $scope ) {
				'owner' => 'owner:' . strtolower( trim( (string) ( $record['target'] ?? '' ), " \t\n\r\0\x0B/" ) ),
				'repository' => 'repository:' . (string) ( $record['authority_id'] ?? '' ),
			};
			if ( isset( $targets[ $key ] ) ) {
				if ( $submitted ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Closed reason maps to fixed administrator-safe copy.
					throw new InvalidWebhookInput( InvalidWebhookInput::DUPLICATE_TARGET );
				}
				throw new RuntimeException( 'Only one webhook secret may be stored for each owner or repository.' );
			}
			$targets[ $key ] = true;
		}
	}

	/**
	 * @param StoredCredential $record
	 * @return StoredCredential
	 */
	public function revalidate_stored_credential( string $provider, #[\SensitiveParameter] array $record ): array {
		$record    = array_diff_key( $record, array( 'material_tag' => true ) );
		$validated = $this->validate_credential( $provider, $record, $record['secret'] ?? null );
		if ( $validated !== $record ) {
			throw new RuntimeException( 'Stored provider credential material is no longer canonical under the current policy.' );
		}

		return $validated;
	}

	/**
	 * @param StoredWebhook $record
	 * @return StoredWebhook
	 */
	public function revalidate_stored_webhook( string $provider, #[\SensitiveParameter] array $record ): array {
		$validated = $this->validate_webhook( $provider, $record, $record['secret'] ?? null );
		if ( $validated !== $record ) {
			throw new RuntimeException( 'Stored provider webhook material is no longer canonical under the current policy.' );
		}

		return $validated;
	}

	/** @param SecretsDocument $document */
	public function assert_recovery_credential_fitness( #[\SensitiveParameter] array $document ): void {
		foreach ( $document[ SecretsFile::CREDENTIALS ] as $provider => $records ) {
			$policy = $this->provider_policies->find_credential_policy( $provider );
			if ( null === $policy ) {
				throw new RuntimeException( 'Stored credential fitness could not be verified for an unavailable provider.' );
			}

			foreach ( $records as $record ) {
				$validated = $this->revalidate_stored_credential( $provider, $record );
				$policy->validate_submitted_credential(
					array(
						'label'         => $validated['label'],
						'kind'          => $validated['kind'],
						'configuration' => $validated['configuration'],
					),
					$validated['secret']
				);
			}
		}
	}

	public function writable_id( ?string $id, string $prefix ): string {
		if ( null === $id || '' === trim( $id ) ) {
			$id = $prefix . '_' . bin2hex( random_bytes( 12 ) );
		}

		$id = trim( $id );
		$this->assert_writable_id( $id );

		return $id;
	}

	public function assert_writable_id( mixed $id ): void {
		if ( ! is_string( $id )
			|| SecretsFile::CONSTANT_PROFILE === $id
			|| 1 !== preg_match( '/^[A-Za-z0-9_-]{3,64}$/D', $id )
		) {
			throw new RuntimeException( 'Credential ID is invalid or immutable.' );
		}
	}

	/** @param array<string, mixed> $record */
	public function credential_destroyed( #[\SensitiveParameter] array $record ): bool {
		$destroy_on = $this->credential_destroy_on( $record );

		return null !== $destroy_on && gmdate( 'Y-m-d' ) > $destroy_on;
	}

	/** @param array<string, mixed> $record */
	public function credential_destroy_on( #[\SensitiveParameter] array $record ): ?string {
		if ( true !== ( $record['self_destruct'] ?? false ) ) {
			return null;
		}

		$dates = array_filter(
			array( $record['destroy_on'] ?? null, $record['provider_destroy_on'] ?? null ),
			static fn ( mixed $value ): bool => is_string( $value )
		);
		if ( array() === $dates ) {
			return null;
		}

		sort( $dates, SORT_STRING );

		return $dates[0];
	}

	public function require_date( mixed $value, string $name ): void {
		if ( ! is_string( $value )
			|| 1 !== preg_match( '/\\A(\\d{4})-(\\d{2})-(\\d{2})\\z/D', $value, $matches )
			|| ! checkdate( (int) $matches[2], (int) $matches[3], (int) $matches[1] )
		) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Storage exceptions are caught and escaped at the admin boundary.
			throw new RuntimeException( $name . ' must be a valid date.' );
		}
	}

	public static function new_material_tag(): string {
		return bin2hex( random_bytes( 16 ) );
	}

	/**
	 * @param array<array-key, mixed> $record
	 * @return StoredCredential
	 */
	private function validate_stored_credential( #[\SensitiveParameter] array $record ): array {
		$this->assert_only_keys( $record, array( 'label', 'kind', 'configuration', 'secret', 'self_destruct', 'destroy_on', 'provider_destroy_on', 'material_tag' ), 'A provider credential contains unsupported fields.' );
		if ( ! is_array( $record['configuration'] ?? null ) ) {
			throw new RuntimeException( 'A provider credential contains invalid configuration.' );
		}

		$retention = $this->parse_self_destruct_fields( $record );
		$validated = array(
			'label'         => $this->required_string( $record['label'] ?? null, 'Credential label' ),
			'kind'          => $this->required_string( $record['kind'] ?? null, 'Credential kind' ),
			'configuration' => $record['configuration'],
			'secret'        => $this->required_string( $record['secret'] ?? null, 'Credential secret' ),
		) + $retention;

		if ( array_key_exists( 'material_tag', $record ) ) {
			if ( ! is_string( $record['material_tag'] ) || 1 !== preg_match( '/\A[0-9a-f]{32}\z/', $record['material_tag'] ) ) {
				throw new RuntimeException( 'A provider credential contains an invalid material tag.' );
			}
			$validated['material_tag'] = $record['material_tag'];
		}

		return $validated;
	}

	/**
	 * @param array<array-key, mixed> $record
	 * @return StoredWebhook
	 */
	private function validate_stored_webhook( #[\SensitiveParameter] array $record ): array {
		$this->assert_only_keys( $record, array( 'label', 'scope', 'target', 'authority_id', 'revision', 'origin', 'secret' ), 'A provider webhook secret contains unsupported fields.' );

		return $this->build_webhook_record( $record, $record['revision'] ?? 1, $record['origin'] ?? 'manual' );
	}

	/**
	 * @param array<array-key, mixed> $record
	 * @return array{self_destruct?:true,destroy_on?:string,provider_destroy_on?:string}
	 */
	private function parse_self_destruct_fields( #[\SensitiveParameter] array $record ): array {
		$self_destruct = $record['self_destruct'] ?? false;
		if ( ! is_bool( $self_destruct ) ) {
			throw new RuntimeException( 'Credential self-destruction setting is invalid.' );
		}
		if ( ! $self_destruct ) {
			return array();
		}

		$manual   = $record['destroy_on'] ?? null;
		$provider = $record['provider_destroy_on'] ?? null;
		if ( null !== $manual ) {
			$this->require_date( $manual, 'Credential self-destruction date' );
		}
		if ( null !== $provider ) {
			$this->require_date( $provider, 'Credential provider expiry' );
		}
		if ( null === $manual && null === $provider ) {
			throw new RuntimeException( 'Credential self-destruction requires an expiry date.' );
		}

		$result = array( 'self_destruct' => true );
		if ( is_string( $manual ) ) {
			$result['destroy_on'] = $manual;
		}
		if ( is_string( $provider ) ) {
			$result['provider_destroy_on'] = $provider;
		}

		return $result;
	}

	/**
	 * @param array<array-key, mixed> $record
	 * @return StoredWebhook
	 */
	private function build_webhook_record(
		#[\SensitiveParameter] array $record,
		mixed $revision,
		mixed $origin
	): array {
		if ( ! is_int( $revision ) || $revision < 1 || ! is_string( $origin ) || ! in_array( $origin, array( 'manual', 'assisted' ), true ) ) {
			throw new RuntimeException( 'Webhook profile metadata is invalid.' );
		}

		return array(
			'label'        => $this->required_string( $record['label'] ?? null, 'Webhook secret label' ),
			'scope'        => $this->webhook_scope( $record['scope'] ?? null ),
			'target'       => isset( $record['target'] ) && is_string( $record['target'] ) ? $record['target'] : '',
			'authority_id' => isset( $record['authority_id'] ) && is_string( $record['authority_id'] ) ? $record['authority_id'] : '',
			'revision'     => $revision,
			'origin'       => $origin,
			'secret'       => $this->webhook_secret_value( $record['secret'] ?? null ),
		);
	}

	/**
	 * @param list<string> $names
	 * @return array<string, mixed>
	 */
	private function declared_constants( array $names ): array {
		$values = array();
		foreach ( $names as $name ) {
			if ( ! is_string( $name ) || 1 !== preg_match( '/\ARAN_BOOSTER_[A-Z0-9_]{1,64}\z/D', $name ) ) {
				throw new RuntimeException( 'Provider credential constants are invalid.' );
			}
			$values[ $name ] = is_array( $this->constants )
				? ( array_key_exists( $name, $this->constants ) ? $this->constants[ $name ] : null )
				: ( defined( $name ) ? constant( $name ) : null );
		}

		return $values;
	}

	/** @return 'owner'|'repository' */
	private function webhook_scope( mixed $scope ): string {
		$scope = $this->required_string( $scope, 'Webhook secret scope' );
		if ( ! in_array( $scope, array( 'owner', 'repository' ), true ) ) {
			throw new RuntimeException( 'Webhook secret scope must be owner or repository.' );
		}

		return $scope;
	}

	private function required_string( #[\SensitiveParameter] mixed $value, string $name ): string {
		if ( ! is_string( $value ) || '' === trim( $value ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Storage exceptions are caught and escaped at the admin boundary.
			throw new RuntimeException( $name . ' must be a non-empty string.' );
		}

		return trim( $value );
	}

	private function webhook_secret_value( #[\SensitiveParameter] mixed $value ): string {
		if ( ! is_string( $value ) || strlen( $value ) < 32 || strlen( $value ) > 512
			|| 1 === preg_match( '/[\x00-\x1F\x7F]/', $value )
		) {
			throw new RuntimeException( 'Webhook secrets must contain 32 to 512 bytes without control characters.' );
		}

		return $value;
	}

	/**
	 * @param array<array-key, mixed> $record
	 * @param list<string>            $allowed
	 */
	private function assert_only_keys(
		#[\SensitiveParameter] array $record,
		array $allowed,
		string $message
	): void {
		if ( array() !== array_diff( array_keys( $record ), $allowed ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Storage exceptions are caught and escaped at the admin boundary.
			throw new RuntimeException( $message );
		}
	}
}
