<?php
/**
 * Core-owned adapter binding webhook delivery evidence and profile presence reads to one provider.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\RepositoryProvider;

use Closure;

/** Core-owned adapter that binds evidence and webhook-profile presence reads to one provider. */
final readonly class ProviderBoundWebhookDeliveryEvidenceReader implements AuthenticatedWebhookDeliveryEvidenceReader {

	private Closure $read;

	private ?Closure $has_webhook_profile;

	/**
	 * @param callable(ProviderCode): ?AuthenticatedWebhookDeliveryEvidence $read
	 * @param (callable(ProviderCode): bool)|null                           $has_webhook_profile
	 */
	public function __construct(
		private ProviderCode $provider,
		callable $read,
		?callable $has_webhook_profile = null
	) {
		$this->read                = Closure::fromCallable( $read );
		$this->has_webhook_profile = null === $has_webhook_profile ? null : Closure::fromCallable( $has_webhook_profile );
	}

	public function latest_authenticated_delivery(): ?AuthenticatedWebhookDeliveryEvidence {
		$evidence = ( $this->read )( $this->provider );

		if ( null !== $evidence && ! $evidence->provider->equals( $this->provider ) ) {
			throw new \RuntimeException( 'Authenticated webhook delivery evidence does not match its provider binding.' );
		}

		return $evidence;
	}

	public function has_webhook_profile(): bool {
		return null !== $this->has_webhook_profile && (bool) ( $this->has_webhook_profile )( $this->provider );
	}
}
