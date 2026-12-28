<?php
/**
 * Core-owned cryptographic webhook signature verifier and replay guard.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Webhook;

use Closure;
use RAN\Deployment\DeploymentStorageFailure;
use RAN\RepositoryProvider\InvalidWebhookInput;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderWebhookPolicy;
use RAN\RepositoryProvider\SignedWebhookVerification;
use RAN\RepositoryProvider\WebhookRejected;
use RAN\RepositoryProvider\WebhookRequest;
use RAN\RepositoryProvider\WebhookVerificationSchemePolicy;
use RAN\Secrets\SecretsFile;
use RAN\Storage\AtomicStorage;
use Throwable;

/**
 * Verifies inbound provider webhooks under Core-owned verification schemes.
 *
 * Supports hub-hmac-sha256 (default), raw-hmac-sha256, shared-token, and standard-webhooks (v1)
 * with constant-time signature checks, timestamp window validation, and post-authentication replay protection.
 */
final readonly class SignedWebhookVerifier {

	private const MIN_SECRET_BYTES                     = 32;
	private const MAX_SECRET_BYTES                     = 512;
	private const MAX_SHARED_TOKEN_BYTES               = 256;
	private const STANDARD_WEBHOOKS_KEY_PREFIX         = 'whsec_';
	private const MIN_STANDARD_WEBHOOKS_KEY_BYTES      = 24;
	private const MAX_STANDARD_WEBHOOKS_ID_BYTES       = 191;
	private const MAX_STANDARD_WEBHOOKS_SIGNATURES     = 16;
	private const STANDARD_WEBHOOKS_TOLERANCE_SECONDS  = 300;
	private const STANDARD_WEBHOOKS_REPLAY_TTL_SECONDS = 660;
	private const REPLAY_PRUNE_LIMIT                   = 32;

	private Closure $clock;
	private ?Closure $replay_guard;

	/**
	 * @param (callable(): int)|null                     $clock        Optional Unix-second clock override for deterministic verification tests.
	 * @param (callable(string, string, int): bool)|null $replay_guard Optional replay-claim callback returning true once per delivery ID.
	 */
	public function __construct(
		private SecretsFile $secrets,
		?callable $clock = null,
		?callable $replay_guard = null
	) {
		$this->clock        = null === $clock ? static fn (): int => time() : $clock( ... );
		$this->replay_guard = null === $replay_guard ? null : $replay_guard( ... );
	}

	/**
	 * Verify an inbound webhook request against the provider's declared Core scheme and stored secrets.
	 *
	 * @throws WebhookRejected          When verification headers, timestamp, signature, secret set, scheme, or replay checks fail.
	 * @throws DeploymentStorageFailure When durable replay-claim storage is unavailable.
	 */
	public function verify( WebhookRequest $request, ProviderWebhookPolicy $policy ): SignedWebhookVerification {
		return $this->verify_with_claim( $request, $policy )['verification'];
	}

	/**
	 * Verify an inbound webhook request and return an optional one-shot release callback scoped to this request's replay claim token.
	 *
	 * @return array{verification: SignedWebhookVerification, release_claim: (Closure(): bool)|null}
	 * @throws WebhookRejected          When verification headers, timestamp, signature, secret set, scheme, or replay checks fail.
	 * @throws DeploymentStorageFailure When durable replay-claim storage is unavailable.
	 */
	public function verify_with_claim( WebhookRequest $request, ProviderWebhookPolicy $policy ): array {
		$release_claim = null;
		$matches       = match ( $this->resolve_scheme( $policy ) ) {
			WebhookVerificationSchemePolicy::HUB_HMAC_SHA256   => $this->verify_hmac_sha256( $request, $policy, 'sha256=' ),
			WebhookVerificationSchemePolicy::RAW_HMAC_SHA256   => $this->verify_hmac_sha256( $request, $policy, '' ),
			WebhookVerificationSchemePolicy::SHARED_TOKEN      => $this->verify_shared_token( $request, $policy ),
			WebhookVerificationSchemePolicy::STANDARD_WEBHOOKS => $this->verify_standard_webhooks( $request, $release_claim ),
			default                                            => throw $this->authentication_failed( 'verification_scheme_unsupported' ),
		};

		return array(
			'verification'  => new SignedWebhookVerification( $request->get_provider(), $this->sort_matches( $matches ) ),
			'release_claim' => $release_claim,
		);
	}

	private function resolve_scheme( ProviderWebhookPolicy $policy ): string {
		if ( ! $policy instanceof WebhookVerificationSchemePolicy ) {
			return WebhookVerificationSchemePolicy::HUB_HMAC_SHA256;
		}

		try {
			$scheme = $policy->get_verification_scheme();
		} catch ( Throwable ) {
			throw $this->authentication_failed( 'verification_scheme_unsupported' );
		}

		if ( ! in_array( $scheme, WebhookVerificationSchemePolicy::SCHEMES, true ) ) {
			throw $this->authentication_failed( 'verification_scheme_unsupported' );
		}

		return $scheme;
	}

	/**
	 * @return non-empty-list<array{id: string, scope: string, target: string, authority_id: string}>
	 */
	private function verify_hmac_sha256( WebhookRequest $request, ProviderWebhookPolicy $policy, string $prefix ): array {
		$signature = $this->hmac_signature( $request, $policy, $prefix );
		$materials = $this->load_materials( $request->get_provider() );

		$matches = array();
		foreach ( $materials as $id => $material ) {
			$profile  = $this->profile( $id, $material );
			$expected = $prefix . hash_hmac( 'sha256', $request->get_body(), $profile['secret'] );
			if ( hash_equals( $expected, $signature ) ) {
				unset( $profile['secret'] );
				$matches[] = $profile;
			}
		}

		if ( array() === $matches ) {
			throw $this->authentication_failed( 'signature_mismatch' );
		}

		return $matches;
	}

	/**
	 * @return non-empty-list<array{id: string, scope: string, target: string, authority_id: string}>
	 */
	private function verify_shared_token( WebhookRequest $request, ProviderWebhookPolicy $policy ): array {
		$token     = $this->shared_token( $request, $policy );
		$materials = $this->load_materials( $request->get_provider() );

		// Keyed fixed-length digests prevent hash_equals() from leaking stored secret lengths.
		$compare_key  = random_bytes( 32 );
		$token_digest = hash_hmac( 'sha256', $token, $compare_key, true );
		$matches      = array();
		foreach ( $materials as $id => $material ) {
			$profile         = $this->profile( $id, $material );
			$expected_digest = hash_hmac( 'sha256', $profile['secret'], $compare_key, true );
			if ( hash_equals( $expected_digest, $token_digest ) && hash_equals( $profile['secret'], $token ) ) {
				unset( $profile['secret'] );
				$matches[] = $profile;
			}
		}

		if ( array() === $matches ) {
			throw $this->authentication_failed( 'signature_mismatch' );
		}

		return $matches;
	}

	/**
	 * @param (Closure(): bool)|null $release_claim Populated with a one-shot release callback scoped to this delivery's replay claim.
	 * @return non-empty-list<array{id: string, scope: string, target: string, authority_id: string}>
	 */
	private function verify_standard_webhooks( WebhookRequest $request, ?Closure &$release_claim ): array {
		$webhook_id = $this->standard_webhooks_id( $request );
		$timestamp  = $this->standard_webhooks_timestamp( $request );
		$signatures = $this->standard_webhooks_signatures( $request );

		$now = ( $this->clock )();
		if ( $timestamp['value'] < $now - self::STANDARD_WEBHOOKS_TOLERANCE_SECONDS
			|| $timestamp['value'] > $now + self::STANDARD_WEBHOOKS_TOLERANCE_SECONDS
		) {
			throw $this->authentication_failed( 'timestamp_expired' );
		}

		$materials      = $this->load_materials( $request->get_provider() );
		$signed_content = $webhook_id . '.' . $timestamp['raw'] . '.' . $request->get_body();
		$matches        = array();
		$decoded_count  = 0;

		foreach ( $materials as $id => $material ) {
			$profile = $this->profile( $id, $material );
			$raw_key = self::decode_standard_webhooks_secret( $profile['secret'] );
			if ( null === $raw_key ) {
				continue;
			}
			++$decoded_count;
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Standard Webhooks v1 defines signatures as base64-encoded HMAC-SHA256 digests; this is not obfuscation.
			$expected = base64_encode( hash_hmac( 'sha256', $signed_content, $raw_key, true ) );

			foreach ( $signatures as $candidate ) {
				if ( hash_equals( $expected, $candidate ) ) {
					unset( $profile['secret'] );
					$matches[] = $profile;
					break;
				}
			}
		}

		if ( 0 === $decoded_count ) {
			throw $this->authentication_failed( 'secret_invalid' );
		}

		if ( array() === $matches ) {
			throw $this->authentication_failed( 'signature_mismatch' );
		}

		// Consume webhook-id only after cryptographic signature and timestamp validation succeed.
		$release_claim = $this->claim_replay_id(
			$request->get_provider()->value,
			$webhook_id,
			self::STANDARD_WEBHOOKS_REPLAY_TTL_SECONDS
		);

		return $matches;
	}

	/**
	 * @return array<array-key, mixed>
	 */
	private function load_materials( ProviderCode $provider ): array {
		try {
			$materials = $this->secrets->webhook_materials( $provider, intake: true );
		} catch ( InvalidWebhookInput $failure ) {
			// The store refuses an over-limit set before any provider policy runs.
			throw $this->authentication_failed( InvalidWebhookInput::CAPACITY === $failure->reason ? 'profiles_over_limit' : 'secret_store_unavailable' );
		} catch ( Throwable ) {
			throw $this->authentication_failed( 'secret_store_unavailable' );
		}

		if ( array() === $materials ) {
			throw $this->authentication_failed( 'profiles_missing' );
		}
		// The read-only constant secret is the one profile outside the stored limit.
		$stored = count( $materials ) - ( isset( $materials[ SecretsFile::CONSTANT_PROFILE ] ) ? 1 : 0 );
		if ( $stored > SecretsFile::webhook_profile_limit() ) {
			// Fail closed: a lowered limit must also lower unauthenticated HMAC work.
			throw $this->authentication_failed( 'profiles_over_limit' );
		}

		return $materials;
	}

	private function hmac_signature( WebhookRequest $request, ProviderWebhookPolicy $policy, string $prefix ): string {
		$value = $this->single_raw_header( $request, $policy->get_signature_header() );
		if ( 1 !== preg_match( '/\A' . preg_quote( $prefix, '/' ) . '[a-f0-9]{64}\z/D', $value ) ) {
			throw $this->authentication_failed( 'signature_malformed' );
		}

		return $value;
	}

	private function shared_token( WebhookRequest $request, ProviderWebhookPolicy $policy ): string {
		$value = $this->single_raw_header( $request, $policy->get_signature_header() );
		if ( '' === trim( $value )
			|| strlen( $value ) < self::MIN_SECRET_BYTES
			|| strlen( $value ) > self::MAX_SHARED_TOKEN_BYTES
			|| 1 === preg_match( '/[\x00-\x1F\x7F]/', $value )
		) {
			throw $this->authentication_failed( 'signature_malformed' );
		}

		return $value;
	}

	private function standard_webhooks_id( WebhookRequest $request ): string {
		$value = $this->single_raw_header( $request, 'webhook-id' );
		// Reject whitespace, control characters, and '.' to prevent delimiter ambiguity in id.timestamp.body.
		if ( strlen( $value ) > self::MAX_STANDARD_WEBHOOKS_ID_BYTES
			|| 1 !== preg_match( '/\A[\x21-\x2D\x2F-\x7E]+\z/D', $value )
		) {
			throw $this->authentication_failed( 'signature_malformed' );
		}

		return $value;
	}

	/**
	 * @return array{raw: string, value: int}
	 */
	private function standard_webhooks_timestamp( WebhookRequest $request ): array {
		$value = $this->single_raw_header( $request, 'webhook-timestamp' );
		if ( 1 !== preg_match( '/\A(?:0|[1-9][0-9]{0,18})\z/D', $value ) ) {
			throw $this->authentication_failed( 'signature_malformed' );
		}
		$timestamp = filter_var( $value, FILTER_VALIDATE_INT );
		if ( false === $timestamp ) {
			throw $this->authentication_failed( 'signature_malformed' );
		}

		return array(
			'raw'   => $value,
			'value' => $timestamp,
		);
	}

	/**
	 * @return non-empty-list<string>
	 */
	private function standard_webhooks_signatures( WebhookRequest $request ): array {
		$tokens = explode( ' ', $this->single_raw_header( $request, 'webhook-signature' ) );
		if ( count( $tokens ) > self::MAX_STANDARD_WEBHOOKS_SIGNATURES ) {
			throw $this->authentication_failed( 'signature_malformed' );
		}

		$v1_signatures = array();
		foreach ( $tokens as $token ) {
			if ( 1 !== substr_count( $token, ',' ) ) {
				throw $this->authentication_failed( 'signature_malformed' );
			}
			list( $version, $digest ) = explode( ',', $token, 2 );
			if ( 1 !== preg_match( '/\A[a-z][a-z0-9]{0,15}\z/D', $version )
				|| 1 !== preg_match( '/\A[A-Za-z0-9+\/_=-]{1,128}\z/D', $digest )
			) {
				throw $this->authentication_failed( 'signature_malformed' );
			}
			if ( 'v1' !== $version ) {
				continue;
			}
			if ( 1 !== preg_match( '/\A[A-Za-z0-9+\/]{43}=\z/D', $digest ) ) {
				throw $this->authentication_failed( 'signature_malformed' );
			}
			$v1_signatures[] = $digest;
		}

		if ( array() === $v1_signatures ) {
			throw $this->authentication_failed( 'signature_malformed' );
		}

		return $v1_signatures;
	}

	private function single_raw_header( WebhookRequest $request, string $header_name ): string {
		$values = $request->get_raw_header_values( $header_name );
		if ( array() === $values ) {
			throw $this->authentication_failed( 'signature_missing' );
		}
		if ( 1 !== count( $values ) ) {
			throw $this->authentication_failed( 'signature_malformed' );
		}

		return $values[0];
	}

	/**
	 * Decode a strict canonical Standard Webhooks v1 secret (`whsec_`-prefixed or raw standard base64, >= 24 decoded bytes).
	 *
	 * Returns raw key bytes on success or null when the secret is malformed, non-canonical, or outside bounds.
	 */
	public static function decode_standard_webhooks_secret( #[\SensitiveParameter] string $secret ): ?string {
		if ( strlen( $secret ) > self::MAX_SECRET_BYTES ) {
			return null;
		}

		$encoded = str_starts_with( $secret, self::STANDARD_WEBHOOKS_KEY_PREFIX )
			? substr( $secret, strlen( self::STANDARD_WEBHOOKS_KEY_PREFIX ) )
			: $secret;

		if ( '' === $encoded
			|| 0 !== strlen( $encoded ) % 4
			|| 1 !== preg_match( '/\A[A-Za-z0-9+\/]+={0,2}\z/D', $encoded )
		) {
			return null;
		}

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Standard Webhooks symmetric secrets are strict base64-encoded key bytes; this is not obfuscation.
		$decoded = base64_decode( $encoded, true );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Canonical base64 verification prevents accepting malformed or non-canonical secret encodings.
		if ( false === $decoded || strlen( $decoded ) < self::MIN_STANDARD_WEBHOOKS_KEY_BYTES || ! hash_equals( base64_encode( $decoded ), $encoded ) ) {
			return null;
		}

		return $decoded;
	}

	/**
	 * Atomically claim `(provider, webhook_id)` in durable option storage and return a scoped one-shot release callback.
	 *
	 * @return (Closure(): bool)|null
	 * @throws WebhookRejected          When an active replay claim already exists.
	 * @throws DeploymentStorageFailure When durable replay-claim storage is unavailable.
	 */
	private function claim_replay_id( string $provider, string $webhook_id, int $ttl_seconds ): ?Closure {
		if ( null !== $this->replay_guard ) {
			try {
				$claimed = ( $this->replay_guard )( $provider, $webhook_id, $ttl_seconds );
			} catch ( Throwable $failure ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed safe message with internal exception cause preserved for diagnostics; never rendered.
				throw DeploymentStorageFailure::unavailable( $failure );
			}
			if ( ! $claimed ) {
				throw $this->authentication_failed( 'delivery_replayed' );
			}

			return null;
		}

		$option = AtomicStorage::WEBHOOK_REPLAY_PREFIX . substr( hash( 'sha256', $provider . "\0" . $webhook_id ), 0, 40 );
		$now    = ( $this->clock )();
		try {
			$claim = AtomicStorage::claim_option_lease( $option, $ttl_seconds, $now );
		} catch ( Throwable $failure ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed safe message with internal exception cause preserved for diagnostics; never rendered.
			throw DeploymentStorageFailure::unavailable( $failure );
		}
		if ( 'error' === $claim['status'] ) {
			throw DeploymentStorageFailure::unavailable();
		}
		if ( 'claimed' !== $claim['status'] || null === $claim['lease'] ) {
			throw $this->authentication_failed( 'delivery_replayed' );
		}

		try {
			AtomicStorage::prune_expired_option_leases( AtomicStorage::WEBHOOK_REPLAY_PREFIX, $now, self::REPLAY_PRUNE_LIMIT );
		} catch ( Throwable $failure ) {
			// Opportunistic expired-row cleanup must never interrupt an already-claimed delivery.
			unset( $failure );
		}

		$lease    = $claim['lease'];
		$released = false;

		return static function () use ( $option, $lease, &$released ): bool {
			if ( $released ) {
				return false;
			}
			$released = true;

			return AtomicStorage::release_option_lease( $option, $lease );
		};
	}

	/**
	 * @param non-empty-list<array{id: string, scope: string, target: string, authority_id: string}> $matches
	 * @return non-empty-list<array{id: string, scope: string, target: string, authority_id: string}>
	 */
	private function sort_matches( array $matches ): array {
		usort(
			$matches,
			static function ( array $left, array $right ): int {
				$priority = array(
					'repository' => 0,
					'owner'      => 1,
				);

				$scope_order = ( $priority[ $left['scope'] ] ?? 2 ) <=> ( $priority[ $right['scope'] ] ?? 2 );

				return 0 !== $scope_order ? $scope_order : strcmp( $left['id'], $right['id'] );
			}
		);

		return $matches;
	}

	/**
	 * @return array{id: string, scope: string, target: string, authority_id: string, secret: string}
	 */
	private function profile( mixed $id, #[\SensitiveParameter] mixed $material ): array {
		if ( ! is_string( $id ) || '' === $id || ! is_array( $material )
			|| ! is_string( $material['scope'] ?? null )
			|| ! is_string( $material['target'] ?? null )
			|| ! is_string( $material['secret'] ?? null )
		) {
			throw $this->authentication_failed( 'profile_invalid' );
		}

		$secret = $material['secret'];
		if ( strlen( $secret ) < self::MIN_SECRET_BYTES
			|| strlen( $secret ) > self::MAX_SECRET_BYTES
			|| 1 === preg_match( '/[\x00-\x1F\x7F]/', $secret )
		) {
			throw $this->authentication_failed( 'secret_invalid' );
		}

		$authority_id = $material['authority_id'] ?? '';
		if ( ! is_string( $authority_id ) ) {
			throw $this->authentication_failed( 'profile_invalid' );
		}

		return array(
			'id'           => $id,
			'scope'        => $material['scope'],
			'target'       => $material['target'],
			'authority_id' => $authority_id,
			'secret'       => $secret,
		);
	}

	private function authentication_failed( string $reason ): WebhookRejected {
		return new WebhookRejected( 401, 'Webhook authentication failed.', $reason );
	}
}
