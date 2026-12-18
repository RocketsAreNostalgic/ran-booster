<?php
/**
 * Optional Provider API 17 capability for pure, network-free multi-host repository and webhook URL resolution.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\RepositoryProvider;

use RAN\Provider\ProviderCapability;

/**
 * Optional capability allowing self-hosted or multi-host providers to resolve repository and webhook settings URLs.
 *
 * Implementations MUST be pure and perform zero network calls, deriving canonical HTTPS URLs solely from
 * the locator, optional provider repository identity, and locally saved credential metadata. When a provider
 * implements this interface and returns `null`, returns an invalid URL, or throws, Core omits the link and
 * skips Update URI mismatch warnings rather than falling back to `ProviderMetadata::$repository_url_base`.
 */
interface RepositoryWebUrlResolver extends ProviderCapability {

	/**
	 * Resolve the canonical HTTPS web URL for a repository (ports `1..65535` and subpaths allowed), or null.
	 */
	public function repository_web_url(
		string $locator,
		string $provider_repository_id = '',
		?string $credential_id = null
	): ?string;

	/**
	 * Resolve the canonical HTTPS webhook settings page URL for a repository (ports `1..65535` and subpaths allowed), or null.
	 */
	public function repository_webhook_settings_url(
		string $locator,
		string $provider_repository_id = '',
		?string $credential_id = null
	): ?string;
}
