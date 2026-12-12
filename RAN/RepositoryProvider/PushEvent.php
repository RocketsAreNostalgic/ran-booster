<?php
/**
 * Normalized inbound push webhook event value object crossing the provider boundary.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\RepositoryProvider;

use InvalidArgumentException;

/** Immutable, bounded push event emitted by a provider WebhookNormalizer. */
final readonly class PushEvent {

	public string $repository;

	/** @throws InvalidArgumentException When any push event field is blank, oversized, or contains control characters. */
	public function __construct(
		public ProviderCode $provider,
		string $repository,
		public string $provider_repository_id,
		public string $branch,
		public string $commit,
		public string $delivery_id
	) {
		$this->repository = RepositoryLocator::require_valid( $repository );
		$this->require_bounded_value( $provider_repository_id, 191 );
		$this->require_bounded_value( $branch, 255 );
		$this->require_bounded_value( $commit, 191 );
		$this->require_bounded_value( $delivery_id, 191 );
	}

	/**
	 * @return array{
	 *     provider: string,
	 *     repository: string,
	 *     provider_repository_id: string,
	 *     branch: string,
	 *     commit: string,
	 *     delivery_id: string
	 * }
	 */

	public function to_array(): array {
		return array(
			'provider'               => $this->provider->value,
			'repository'             => $this->repository,
			'provider_repository_id' => $this->provider_repository_id,
			'branch'                 => $this->branch,
			'commit'                 => $this->commit,
			'delivery_id'            => $this->delivery_id,
		);
	}

	private function require_bounded_value( string $value, int $maximum_bytes ): void {
		if ( '' === trim( $value )
			|| strlen( $value ) > $maximum_bytes
			|| 1 === preg_match( '/[\x00-\x1F\x7F]/', $value ) ) {
			throw new InvalidArgumentException( 'Required push event data is invalid.' );
		}
	}
}
