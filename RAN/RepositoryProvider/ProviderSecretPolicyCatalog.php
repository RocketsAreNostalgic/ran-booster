<?php
/**
 * Per-request catalog of registered provider secret policies and host-determining field metadata.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\RepositoryProvider;

use RuntimeException;

/**
 * Per-request catalog of validated provider credential and webhook secret policies.
 */
final class ProviderSecretPolicyCatalog {
	/** @var array<string, array{credential: ProviderCredentialPolicy|null, webhook: ProviderWebhookPolicy|null, host_determining_fields: array<string, list<string>>}> */
	private array $policies = array();

	/**
	 * Register validated secret policies and host-determining credential field keys for a provider.
	 *
	 * @param array<string, list<string>> $host_determining_fields Credential kind code to host-determining field keys.
	 * @throws InvalidProviderPolicy When the provider is already registered or any policy/field mapping is invalid.
	 */
	public function register(
		ProviderCode $provider,
		?ProviderCredentialPolicy $credential_policy,
		?ProviderWebhookPolicy $webhook_policy,
		array $host_determining_fields = array()
	): void {
		$code = $provider->value;

		if ( isset( $this->policies[ $code ] ) ) {
			throw InvalidProviderPolicy::duplicate_provider();
		}

		try {
			$credential_provider = null === $credential_policy ? null : $credential_policy->get_provider();
		} catch ( \Throwable ) {
			throw InvalidProviderPolicy::unavailable_credential_policy();
		}

		try {
			$webhook_provider = null === $webhook_policy ? null : $webhook_policy->get_provider();
		} catch ( \Throwable ) {
			throw InvalidProviderPolicy::unavailable_webhook_policy();
		}

		if ( null !== $credential_provider && ! $credential_provider->equals( $provider ) ) {
			throw InvalidProviderPolicy::mismatched_provider();
		}

		if ( null !== $webhook_provider && ! $webhook_provider->equals( $provider ) ) {
			throw InvalidProviderPolicy::mismatched_provider();
		}

		$normalized_host_fields = array();
		foreach ( $host_determining_fields as $kind => $keys ) {
			if ( ! is_string( $kind ) || '' === $kind || ! is_array( $keys ) ) {
				throw InvalidProviderPolicy::unavailable_credential_policy();
			}
			$unique = array();
			foreach ( $keys as $key ) {
				if ( ! is_string( $key ) || '' === $key ) {
					throw InvalidProviderPolicy::unavailable_credential_policy();
				}
				$unique[ $key ] = true;
			}
			$list = array_keys( $unique );
			sort( $list, SORT_STRING );
			$normalized_host_fields[ $kind ] = $list;
		}

		$this->policies[ $code ] = array(
			'credential'              => $credential_policy,
			'webhook'                 => $webhook_policy,
			'host_determining_fields' => $normalized_host_fields,
		);
	}

	/**
	 * Remove any registered secret policies for a provider excluded during registration.
	 */
	public function remove( ProviderCode $provider ): void {
		unset( $this->policies[ $provider->value ] );
	}

	/**
	 * Return sorted host-determining credential configuration field keys declared for a provider kind,
	 * or null when the provider or credential kind has no registered host-determining policy.
	 *
	 * @return list<string>|null
	 */
	public function host_determining_fields( ProviderCode|string $provider, string $kind ): ?array {
		$provider = $this->normalize_code( $provider );
		$fields   = $this->policies[ $provider->value ]['host_determining_fields'] ?? null;

		if ( ! is_array( $fields ) || ! array_key_exists( $kind, $fields ) ) {
			return null;
		}

		return $fields[ $kind ];
	}

	public function credential_policy( ProviderCode|string $provider ): ProviderCredentialPolicy {
		$provider = $this->normalize_code( $provider );
		$policy   = $this->policies[ $provider->value ]['credential'] ?? null;

		if ( null === $policy ) {
			throw new RuntimeException( 'Credential provider is not supported.' );
		}

		return $policy;
	}


	public function find_credential_policy( ProviderCode|string $provider ): ?ProviderCredentialPolicy {
		$provider = $this->normalize_code( $provider );

		return $this->policies[ $provider->value ]['credential'] ?? null;
	}


	public function webhook_policy( ProviderCode|string $provider ): ProviderWebhookPolicy {
		$provider = $this->normalize_code( $provider );
		$policy   = $this->policies[ $provider->value ]['webhook'] ?? null;

		if ( null === $policy ) {
			throw new RuntimeException( 'Webhook provider is not supported.' );
		}

		return $policy;
	}


	public function find_webhook_policy( ProviderCode|string $provider ): ?ProviderWebhookPolicy {
		$provider = $this->normalize_code( $provider );

		return $this->policies[ $provider->value ]['webhook'] ?? null;
	}

	private function normalize_code( ProviderCode|string $provider ): ProviderCode {
		try {
			return $provider instanceof ProviderCode ? $provider : ProviderCode::parse( $provider );
		} catch ( InvalidProviderCode ) {
			throw new RuntimeException( 'Credential provider is not supported.' );
		}
	}
}
