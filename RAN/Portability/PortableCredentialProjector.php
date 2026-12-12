<?php

declare(strict_types=1);

namespace RAN\Portability;

use JsonException;
use RAN\Secrets\SecretsDocumentCodec;
use RuntimeException;

/**
 * Projects verified blueprint credentials into deterministic target storage records.
 *
 * Target IDs derive solely from the secret-free blueprint identity, provider, normalized
 * non-secret credential fields, and blueprint bindings (packages + lookup role) so printed
 * IDs cannot confirm guessed secrets.
 *
 * @internal Portability projection helper used by SecretsFile::import_credentials_if_absent().
 * @phpstan-import-type StoredCredential from SecretsDocumentCodec
 */
final class PortableCredentialProjector {

	public function __construct(
		private readonly SecretsDocumentCodec $documents
	) {
	}

	/**
	 * Projects verified blueprint credentials into deterministic provider-scoped records.
	 *
	 * @param array<array-key, BlueprintCredential> $credentials
	 * @return list<array{provider:string,id:string,record:StoredCredential}>
	 * @throws RuntimeException When a credential is outside the blueprint, fails validation, or collides with another credential in the batch.
	 */
	public function project(
		#[\SensitiveParameter] PackageBlueprint $blueprint,
		#[\SensitiveParameter] array $credentials
	): array {
		$artifact_identity = $blueprint->artifact_identity();
		$records           = array();
		$seen              = array();

		foreach ( $credentials as $credential ) {
			if ( ! $this->blueprint_contains_credential( $blueprint, $credential ) ) {
				throw new RuntimeException( 'The portability credential is not part of this blueprint.' );
			}

			$provider = $this->documents->provider_value( $credential->provider );
			$record   = $this->documents->validate_credential(
				$provider,
				array(
					'label'         => $credential->label,
					'kind'          => $credential->kind,
					'configuration' => $credential->configuration,
				),
				$credential->reveal_secret(),
				true
			);
			$id       = $this->portable_credential_id( $artifact_identity, $provider, $record, $credential );
			$key      = $provider . "\0" . $id;
			if ( isset( $seen[ $key ] ) && $seen[ $key ] !== $record ) {
				throw new RuntimeException( 'A portability credential conflicts with another credential in this blueprint.' );
			}
			$seen[ $key ] = $record;
			$records[]    = array(
				'provider' => $provider,
				'id'       => $id,
				'record'   => $record,
			);
		}

		return $records;
	}

	private function blueprint_contains_credential(
		#[\SensitiveParameter] PackageBlueprint $blueprint,
		#[\SensitiveParameter] BlueprintCredential $needle
	): bool {
		$expected = $needle->to_array();
		$values   = self::comparable_value( array_diff_key( $expected, array( 'secret' => true ) ) );
		foreach ( $blueprint->credentials as $credential ) {
			$candidate = $credential->to_array();
			if ( hash_equals( $expected['secret'], $candidate['secret'] )
				&& self::comparable_value( array_diff_key( $candidate, array( 'secret' => true ) ) ) === $values ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Replace objects with tagged arrays so `===` compares values, not identity.
	 *
	 * `to_array()` returns an empty configuration as a new object on every call.
	 * The NUL tag cannot collide with a canonical key, which is control-free text.
	 */
	private static function comparable_value( #[\SensitiveParameter] mixed $value ): mixed {
		if ( $value instanceof \stdClass ) {
			$value = array( "\0object" => get_object_vars( $value ) );
		}

		return is_array( $value ) ? array_map( self::comparable_value( ... ), $value ) : $value;
	}

	/**
	 * Derives the deterministic target credential ID from the secret-free blueprint, non-secret profile fields, and blueprint bindings.
	 *
	 * @param array<string, mixed> $record
	 */
	private function portable_credential_id(
		string $artifact_identity,
		string $provider,
		#[\SensitiveParameter] array $record,
		#[\SensitiveParameter] BlueprintCredential $credential
	): string {
		$profile = array_diff_key(
			$record,
			array(
				'secret'       => true,
				'material_tag' => true,
			)
		);
		if ( isset( $profile['configuration'] ) && array() === $profile['configuration'] ) {
			$profile['configuration'] = (object) array();
		}
		$packages = $credential->packages;
		usort( $packages, static fn( array $left, array $right ): int => strcmp( $left['type'] . "\0" . $left['identifier'], $right['type'] . "\0" . $right['identifier'] ) );
		$identity = self::sort_keys(
			array(
				'bindings' => array(
					'packages'      => $packages,
					'public_lookup' => $credential->public_lookup,
				),
				'profile'  => $profile,
				'provider' => $provider,
			)
		);

		try {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Hash input only; exceptions fail closed before mutation.
			$target_key = hash( 'sha256', json_encode( $identity, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
		} catch ( JsonException ) {
			throw new RuntimeException( 'The portability credential could not be identified safely.' );
		}

		return 'portable_' . substr( hash( 'sha256', $artifact_identity . "\0" . $target_key ), 0, 55 );
	}

	private static function sort_keys( mixed $value ): mixed {
		if ( ! is_array( $value ) ) {
			return $value;
		}
		foreach ( $value as &$item ) {
			$item = self::sort_keys( $item );
		}
		unset( $item );
		if ( ! array_is_list( $value ) ) {
			ksort( $value, SORT_STRING );
		}

		return $value;
	}
}
