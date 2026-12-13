<?php
/**
 * Provider-bound read-only credential store contract.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\RepositoryProvider;

/**
 * Read-only credentials bound to the provider being registered.
 */
interface ProviderCredentialStore {

	/**
	 * Return display-safe credential profiles for this provider.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function credential_profiles(): array;

	/**
	 * Return one secret-bearing credential, or the provider default when ID is null.
	 *
	 * @return array<string, mixed>|null
	 */
	public function credential_material( ?string $id = null ): ?array;
}
