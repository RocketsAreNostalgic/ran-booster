<?php
/**
 * Provider-bound read-only webhook delivery evidence and profile presence contract.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\RepositoryProvider;

/**
 * Reads authenticated webhook delivery evidence and webhook-profile presence bound to one provider.
 *
 * Deliberately reveals neither webhook records nor signing material.
 */
interface AuthenticatedWebhookDeliveryEvidenceReader {

	public function latest_authenticated_delivery(): ?AuthenticatedWebhookDeliveryEvidence;

	public function has_webhook_profile(): bool;
}
