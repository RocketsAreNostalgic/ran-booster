<?php
/**
 * Composable webhook secret normalization, scope authorization, and settings-link policy helper.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\RepositoryProvider\Support;

use Closure;
use InvalidArgumentException;
use RAN\RepositoryProvider\InvalidWebhookInput;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderWebhookPolicy;
use RAN\RepositoryProvider\SignedWebhookVerification;
use RuntimeException;

/**
 * Parameterized ProviderWebhookPolicy enforcing bounded secret validation, scope authorization, and settings URLs.
 */
final readonly class StandardWebhookPolicy implements ProviderWebhookPolicy {

	private const DEFAULT_MIN_SECRET_BYTES = 32;
	private const DEFAULT_MAX_SECRET_BYTES = 512;

	/** @var list<string> */
	private array $retained_headers;

	private string $signature_header;

	/** @var Closure(string): bool */
	private Closure $is_valid_repository;

	/** @var (Closure(string): bool)|null */
	private ?Closure $is_valid_owner;

	/** @var (Closure(string): ?string)|null */
	private ?Closure $settings_url;

	/** @var (Closure(string): ?string)|null */
	private ?Closure $owner_from_repository;

	/** @var list<string> */
	private array $constant_names;

	/** @var (Closure(array<string, mixed>): (?array{label: string, scope: string, target: string, authority_id: string, secret: string}))|null */
	private ?Closure $from_constants;

	/**
	 * @param list<string>                                                                                                                         $retained_headers      HTTP header names retained for webhook verification (must include `$signature_header`).
	 * @param string                                                                                                                               $signature_header      HTTP header carrying the webhook signature.
	 * @param callable(string): bool                                                                                                               $is_valid_repository   Validates a repository-scoped target or locator.
	 * @param (callable(string): bool)|null                                                                                                        $is_valid_owner        Optional owner-scope validator; omit for repository-only providers.
	 * @param (callable(string): ?string)|null                                                                                                     $settings_url          Optional closure returning the provider's remote webhook-settings URL for a locator.
	 * @param (callable(string): ?string)|null                                                                                                     $owner_from_repository Optional closure extracting owner from a repository locator (defaults to segment before `/`).
	 * @param list<string>                                                                                                                         $constant_names        Optional PHP constant names for `get_constant_names()`.
	 * @param (callable(array<string, mixed>): (?array{label: string, scope: string, target: string, authority_id: string, secret: string}))|null $from_constants        Optional constant resolver.
	 * @throws InvalidArgumentException When headers, constants, or secret byte bounds are invalid.
	 */
	public function __construct(
		private ProviderCode $provider,
		array $retained_headers,
		string $signature_header,
		callable $is_valid_repository,
		?callable $is_valid_owner = null,
		?callable $settings_url = null,
		?callable $owner_from_repository = null,
		array $constant_names = array(),
		?callable $from_constants = null,
		private int $min_secret_bytes = self::DEFAULT_MIN_SECRET_BYTES,
		private int $max_secret_bytes = self::DEFAULT_MAX_SECRET_BYTES
	) {
		$normalized_signature = strtolower( trim( $signature_header ) );
		$normalized_retained  = array();
		foreach ( $retained_headers as $header ) {
			$normalized = strtolower( trim( $header ) );
			if ( 1 !== preg_match( '/\A[a-z0-9-]+\z/D', $normalized ) ) {
				throw new InvalidArgumentException( 'Webhook retained header names must be lowercase HTTP header tokens.' );
			}
			$normalized_retained[ $normalized ] = true;
		}
		if ( 1 !== preg_match( '/\A[a-z0-9-]+\z/D', $normalized_signature ) || ! isset( $normalized_retained[ $normalized_signature ] ) || $min_secret_bytes < 1 || $max_secret_bytes < $min_secret_bytes || $max_secret_bytes > self::DEFAULT_MAX_SECRET_BYTES ) {
			throw new InvalidArgumentException( 'Webhook policy headers or secret length bounds are invalid.' );
		}

		$validated_constants = array();
		foreach ( $constant_names as $name ) {
			$trimmed = trim( $name );
			if ( '' === $trimmed || 1 === preg_match( '/[\x00-\x1F\x7F]/', $trimmed ) ) {
				throw new InvalidArgumentException( 'Webhook constant names must be non-empty strings without control characters.' );
			}
			$validated_constants[ $trimmed ] = true;
		}

		$this->retained_headers      = array_keys( $normalized_retained );
		$this->signature_header      = $normalized_signature;
		$this->is_valid_repository   = Closure::fromCallable( $is_valid_repository );
		$this->is_valid_owner        = null === $is_valid_owner ? null : Closure::fromCallable( $is_valid_owner );
		$this->settings_url          = null === $settings_url ? null : Closure::fromCallable( $settings_url );
		$this->owner_from_repository = null === $owner_from_repository ? null : Closure::fromCallable( $owner_from_repository );
		$this->constant_names        = array_keys( $validated_constants );
		$this->from_constants        = null === $from_constants ? null : Closure::fromCallable( $from_constants );
	}

	public function get_provider(): ProviderCode {
		return $this->provider;
	}

	/** @return list<string> */
	public function get_retained_headers(): array {
		return $this->retained_headers;
	}

	public function get_signature_header(): string {
		return $this->signature_header;
	}

	/**
	 * @param array<string, mixed> $metadata
	 * @return array{label: string, scope: string, target: string, authority_id: string, secret: string}
	 * @throws InvalidWebhookInput When target or signing secret fails closed validation.
	 * @throws RuntimeException    When label, scope, or repository authority ID is invalid.
	 */
	public function normalize_webhook( array $metadata, #[\SensitiveParameter] mixed $secret ): array {
		$label            = $this->required_clean_string( $metadata['label'] ?? null, 'Webhook secret label' );
		$scope            = $this->required_clean_string( $metadata['scope'] ?? null, 'Webhook secret scope' );
		$supported_scopes = null !== $this->is_valid_owner ? array( 'owner', 'repository' ) : array( 'repository' );
		if ( ! in_array( $scope, $supported_scopes, true ) ) {
			throw new RuntimeException( 'Webhook secret scope is not supported by this provider.' );
		}
		if ( ! is_string( $secret ) || strlen( $secret ) < $this->min_secret_bytes || strlen( $secret ) > $this->max_secret_bytes || 1 === preg_match( '/[\x00-\x1F\x7F]/', $secret ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Closed reason maps to fixed administrator-safe copy inside InvalidWebhookInput.
			throw new InvalidWebhookInput( InvalidWebhookInput::INVALID_SECRET );
		}

		$raw_target = $metadata['target'] ?? null;
		$target     = is_string( $raw_target ) && 0 === preg_match( '/[\x00-\x1F\x7F]/', $raw_target ) ? trim( $raw_target, ' /' ) : '';
		if ( 'owner' === $scope ) {
			if ( null === $this->is_valid_owner || ! ( $this->is_valid_owner )( $target ) ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Closed reason maps to fixed administrator-safe copy inside InvalidWebhookInput.
				throw new InvalidWebhookInput( InvalidWebhookInput::INVALID_TARGET );
			}
			$authority_id = '';
		} else {
			if ( ! ( $this->is_valid_repository )( $target ) ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Closed reason maps to fixed administrator-safe copy inside InvalidWebhookInput.
				throw new InvalidWebhookInput( InvalidWebhookInput::INVALID_TARGET );
			}
			$authority_id = isset( $metadata['authority_id'] ) && is_string( $metadata['authority_id'] ) ? trim( $metadata['authority_id'] ) : '';
			if ( '' === $authority_id || strlen( $authority_id ) > 191 || 1 === preg_match( '/[\x00-\x1F\x7F]/', $authority_id ) ) {
				throw new RuntimeException( 'Repository-scoped webhook secrets require a stable repository identity.' );
			}
		}

		return array(
			'label'        => $label,
			'scope'        => $scope,
			'target'       => $target,
			'authority_id' => $authority_id,
			'secret'       => $secret,
		);
	}

	/** @return list<string> */
	public function get_constant_names(): array {
		return $this->constant_names;
	}

	/**
	 * @param array<string, mixed> $constants
	 * @return array{label: string, scope: string, target: string, authority_id: string, secret: string}|null
	 */
	public function webhook_from_constants( #[\SensitiveParameter] array $constants ): ?array {
		return null === $this->from_constants ? null : ( $this->from_constants )( $constants );
	}

	public function authorize_webhook( SignedWebhookVerification $verification, string $repository_authority_id, string $repository ): bool {
		$normalized_repository = trim( $repository, '/' );
		if ( '' === $repository_authority_id || ! $verification->get_provider()->equals( $this->provider ) || ! ( $this->is_valid_repository )( $normalized_repository ) ) {
			return false;
		}

		$raw_owner = null !== $this->owner_from_repository
			? ( $this->owner_from_repository )( $normalized_repository )
			: ( str_contains( $normalized_repository, '/' ) ? explode( '/', $normalized_repository, 2 )[0] : null );
		$owner     = is_string( $raw_owner ) && '' !== trim( $raw_owner ) ? strtolower( trim( $raw_owner ) ) : null;

		foreach ( $verification->get_profiles() as $profile ) {
			$scope  = strtolower( trim( $profile['scope'] ) );
			$target = strtolower( trim( $profile['target'], " \t\n\r\0\x0B/" ) );
			if ( ( 'owner' === $scope && null !== $this->is_valid_owner && null !== $owner && '' !== $target && hash_equals( $target, $owner ) )
				|| ( 'repository' === $scope && '' !== $profile['authority_id'] && hash_equals( $profile['authority_id'], $repository_authority_id ) )
			) {
				return true;
			}
		}

		return false;
	}

	public function repository_target_matches( string $target, string $repository_locator ): bool {
		return 0 === strcasecmp( trim( $target, '/' ), trim( $repository_locator, '/' ) );
	}

	public function repository_webhook_settings_url( string $locator ): ?string {
		return null === $this->settings_url ? null : ( $this->settings_url )( $locator );
	}

	private function required_clean_string( mixed $value, string $name ): string {
		if ( ! is_string( $value ) || 1 === preg_match( '/[\x00-\x1F\x7F]/', $value ) || '' === trim( $value, ' ' ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed internal field name in domain policy exception; never rendered directly.
			throw new RuntimeException( $name . ' must be a non-empty string.' );
		}

		return trim( $value, ' ' );
	}
}
