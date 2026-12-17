<?php
/**
 * Optional webhook-policy contract declaring a provider's Core-owned verification scheme.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\RepositoryProvider;

/**
 * Declares which Core-owned verification scheme a ProviderWebhookPolicy uses.
 *
 * Policies that do not implement this interface default to hub-hmac-sha256.
 */
interface WebhookVerificationSchemePolicy {

	public const HUB_HMAC_SHA256   = 'hub-hmac-sha256';
	public const RAW_HMAC_SHA256   = 'raw-hmac-sha256';
	public const SHARED_TOKEN      = 'shared-token';
	public const STANDARD_WEBHOOKS = 'standard-webhooks';

	/** Core-owned verification schemes accepted by Booster. */
	public const SCHEMES = array(
		self::HUB_HMAC_SHA256,
		self::RAW_HMAC_SHA256,
		self::SHARED_TOKEN,
		self::STANDARD_WEBHOOKS,
	);

	/** Return one Core-owned scheme identifier from WebhookVerificationSchemePolicy::SCHEMES. */
	public function get_verification_scheme(): string;
}
