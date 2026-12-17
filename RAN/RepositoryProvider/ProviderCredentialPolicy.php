<?php
/**
 * Provider credential normalization, constant resolution, and submission validation contract.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\RepositoryProvider;

/**
 * Normalizes and validates provider-owned credentials without exposing secrets to Core internals.
 */
interface ProviderCredentialPolicy {

	public function get_provider(): ProviderCode;

	/**
	 * @param array<string, mixed> $metadata Non-secret credential metadata.
	 * @return array{label: string, kind: string, configuration: array<string, mixed>, secret: string}
	 */
	public function normalize_credential( array $metadata, #[\SensitiveParameter] mixed $secret ): array;

	/**
	 * @return list<string>
	 */
	public function get_constant_names(): array;

	/**
	 * @param array<string, mixed> $constants Raw values for the declared constant names.
	 * @return array{label: string, kind: string, configuration: array<string, mixed>, secret: string}|null
	 */
	public function credential_from_constants( #[\SensitiveParameter] array $constants ): ?array;

	/**
	 * Validate newly submitted or replacement credential material, and retained secrets when an edit changes kind.
	 *
	 * Unchanged-kind edits, constant, and imported credentials deliberately bypass this
	 * check so provider format changes do not make historical material unreadable.
	 * Providers without extra submission rules implement a no-op body.
	 *
	 * @param array<string, mixed> $metadata Canonical non-secret credential metadata.
	 * @throws InvalidCredentialInput When submitted credential material violates provider rules.
	 */
	public function validate_submitted_credential(
		array $metadata,
		#[\SensitiveParameter] string $secret
	): void;
}
