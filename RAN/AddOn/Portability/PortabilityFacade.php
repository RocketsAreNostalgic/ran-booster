<?php
/**
 * Public Portability facade contract published to trusted migration add-ons.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\AddOn\Portability;

use InvalidArgumentException;
use JsonException;
use RAN\Admin\Component\AdminIcon;
use RAN\Extension\ExtensionMetadata;

/**
 * Stateless adoption-only boundary published to trusted source bridges.
 */
abstract class PortabilityFacade {

	public const API_VERSION = 6;

	/**
	 * Derive a bounded action for a review or Apply WordPress nonce.
	 *
	 * The expected fingerprint is required only for Apply. This method neither
	 * creates nor authorizes a WordPress nonce. Implementations bind review to
	 * the SHA-256 digest of the complete canonical candidate and bind Apply to
	 * that digest plus the exact `v1:` review fingerprint. Action strings never
	 * contain raw candidate values.
	 */
	final public function nonce_action(
		string $operation,
		PortabilityCandidate $candidate,
		?string $expected_fingerprint
	): string {
		if ( 'review' === $operation && null === $expected_fingerprint ) {
			return 'ran-booster-portability-review-v1-' . $this->candidate_digest( $candidate );
		}
		if ( 'apply' === $operation
			&& is_string( $expected_fingerprint )
			&& 1 === preg_match( '/\Av1:[a-f0-9]{64}\z/D', $expected_fingerprint ) ) {
			return 'ran-booster-portability-apply-v1-' . $this->candidate_digest( $candidate ) . '-' . substr( $expected_fingerprint, 3 );
		}

		throw new InvalidArgumentException( 'The Portability nonce scope is invalid.' );
	}

	abstract public function review( PortabilityCandidate $candidate, string $nonce ): PortabilityReviewResult;

	abstract public function apply(
		PortabilityCandidate $candidate,
		string $expected_fingerprint,
		string $nonce
	): PortabilityApplyResult;

	/**
	 * Check locally whether Booster already manages one installed plugin or theme.
	 *
	 * Performs zero network calls and discloses no repository, branch, policy, or
	 * credential details. Returns null if the current actor lacks migration
	 * capability, inputs are invalid, or Core package storage is unavailable.
	 *
	 * @param 'plugin'|'theme' $type
	 */
	abstract public function is_package_managed( string $type, string $identifier ): ?bool;

	/**
	 * List display-safe saved credential choices for one registered provider.
	 *
	 * Performs zero network calls and returns only opaque profile identifiers
	 * and display labels — never secret bytes, configuration fields, store
	 * paths, or expiry/permission claims. Returns an empty list if the current
	 * actor lacks credential authority, the runtime is unsupported, or the
	 * provider is unknown, unregistered, or has no readable credentials.
	 *
	 * @return list<array{id: string, label: string}>
	 */
	public function available_credentials( string $provider_code ): array {
		unset( $provider_code );
		return array();
	}

	/**
	 * Report a closed first-party add-on failure to Activity and Booster's logger.
	 * Only null or an integer error code in 0..999999 is accepted; any other value fails closed.
	 */
	public function report_failure( string $addon_slug, string $reason, mixed $error_code = null ): bool {
		unset( $addon_slug, $reason, $error_code );
		return false;
	}

	/**
	 * Return decorative SVG icon HTML for a migration mode choice card from optional extension metadata.
	 *
	 * Renders contrast-guarded branding via Core's validated path renderer and falls back to
	 * Core's source-agnostic migrator glyph when metadata, custom paths, or valid colors are omitted.
	 */
	final public function mode_icon_html( ?ExtensionMetadata $extension = null ): string {
		return AdminIcon::extension_markup( $extension, AdminIcon::FALLBACK_MIGRATOR, 'ran-booster-icon', 22, true );
	}

	private function candidate_digest( PortabilityCandidate $candidate ): string {
		try {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Pure canonical contract with exceptions enabled.
			$json = json_encode(
				array(
					'domain'    => 'ran-booster-portability-candidate',
					// Immutable candidate hash-domain schema version; unchanged by API 5/6's additive methods.
					'version'   => 4,
					'candidate' => $candidate->to_array(),
				),
				JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
			);
		} catch ( JsonException ) {
			throw new InvalidArgumentException( 'The Portability candidate could not be scoped safely.' );
		}

		return hash( 'sha256', $json );
	}
}
