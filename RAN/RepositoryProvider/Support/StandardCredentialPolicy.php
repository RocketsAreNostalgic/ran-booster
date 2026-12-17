<?php
/**
 * Composable metadata-driven credential policy helper for repository providers.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\RepositoryProvider\Support;

use Closure;
use InvalidArgumentException;
use RAN\RepositoryProvider\Admin\CredentialKindMetadata;
use RAN\RepositoryProvider\InvalidCredentialInput;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderCredentialPolicy;
use RuntimeException;

/**
 * Validates credential kinds, declared fields, required values, and control characters from CredentialKindMetadata.
 */
final readonly class StandardCredentialPolicy implements ProviderCredentialPolicy {

	/** @var array<string, CredentialKindMetadata> */
	private array $kinds;

	/** @var list<string> */
	private array $allowed_field_keys;

	/** @var (Closure(string, array<string, string>): (array<string, string>|null))|null */
	private ?Closure $host_validator;

	/** @var (Closure(array<string, mixed>, string): void)|null */
	private ?Closure $submission_validator;

	/** @var list<string> */
	private array $constant_names;

	/** @var (Closure(array<string, mixed>): (?array{label: string, kind: string, configuration: array<string, mixed>, secret: string}))|null */
	private ?Closure $from_constants;

	/**
	 * @param list<CredentialKindMetadata>                                                                                                      $kinds                Non-empty list of supported credential kinds with unique codes.
	 * @param (callable(string, array<string, string>): (array<string, string>|null))|null                                                      $host_validator       Optional host configuration validator/normalizer invoked after metadata checks.
	 * @param (callable(array<string, mixed>, string): void)|null                                                                               $submission_validator Optional validator invoked by `validate_submitted_credential()`.
	 * @param list<string>                                                                                                                      $constant_names       Optional PHP constant names read by `credential_from_constants()`.
	 * @param (callable(array<string, mixed>): (?array{label: string, kind: string, configuration: array<string, mixed>, secret: string}))|null $from_constants       Optional constant resolver.
	 * @throws InvalidArgumentException When credential kinds or constant names are invalid.
	 */
	public function __construct(
		private ProviderCode $provider,
		array $kinds,
		?callable $host_validator = null,
		?callable $submission_validator = null,
		array $constant_names = array(),
		?callable $from_constants = null
	) {
		$indexed_kinds = array();
		$allowed_keys  = array();
		foreach ( $kinds as $kind ) {
			if ( ! $kind instanceof CredentialKindMetadata || isset( $indexed_kinds[ $kind->code ] ) ) {
				throw new InvalidArgumentException( 'Credential kinds must be unique CredentialKindMetadata instances.' );
			}
			$indexed_kinds[ $kind->code ] = $kind;
			foreach ( $kind->fields as $field ) {
				$allowed_keys[ $field->key ] = true;
			}
		}
		if ( array() === $indexed_kinds ) {
			throw new InvalidArgumentException( 'Standard credential policy requires at least one credential kind.' );
		}

		$validated_constants = array();
		foreach ( $constant_names as $name ) {
			if ( 1 !== preg_match( '/\ARAN_BOOSTER_[A-Z0-9_]{1,64}\z/D', $name ) ) {
				throw new InvalidArgumentException( 'Credential constant names must match RAN_BOOSTER_[A-Z0-9_]{1,64}.' );
			}
			$validated_constants[ $name ] = true;
		}

		$this->kinds                = $indexed_kinds;
		$this->allowed_field_keys   = array_keys( $allowed_keys );
		$this->host_validator       = null === $host_validator ? null : Closure::fromCallable( $host_validator );
		$this->submission_validator = null === $submission_validator ? null : Closure::fromCallable( $submission_validator );
		$this->constant_names       = array_keys( $validated_constants );
		$this->from_constants       = null === $from_constants ? null : Closure::fromCallable( $from_constants );
	}

	public function get_provider(): ProviderCode {
		return $this->provider;
	}

	/**
	 * @param array<string, mixed> $metadata
	 * @return array{label: string, kind: string, configuration: array<string, string>, secret: string}
	 * @throws InvalidCredentialInput When configuration or secret violates field/control-character rules.
	 * @throws RuntimeException       When label, kind, or structure is invalid.
	 */
	public function normalize_credential( array $metadata, #[\SensitiveParameter] mixed $secret ): array {
		$label = $this->required_clean_string( $metadata['label'] ?? null, 'Credential label' );
		$kind  = $this->required_clean_string( $metadata['kind'] ?? null, 'Credential kind' );
		if ( ! isset( $this->kinds[ $kind ] ) ) {
			throw new RuntimeException( 'Credential kind is not supported by this provider.' );
		}
		if ( ! is_string( $secret ) ) {
			throw new RuntimeException( 'Credential secret must be a non-empty string.' );
		}
		if ( 1 === preg_match( '/[\x00-\x1F\x7F]/', $secret ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Closed reason and fixed administrator-safe copy verified by InvalidCredentialInput.
			throw new InvalidCredentialInput( InvalidCredentialInput::INVALID_SECRET_SHAPE, 'The credential secret cannot contain control characters.' );
		}
		$secret = trim( $secret, ' ' );
		if ( '' === $secret ) {
			throw new RuntimeException( 'Credential secret must be a non-empty string.' );
		}

		$configuration = $metadata['configuration'] ?? array();
		if ( ! is_array( $configuration ) || array() !== array_diff( array_keys( $configuration ), $this->allowed_field_keys ) ) {
			throw new RuntimeException( 'Credential configuration is invalid or contains unsupported fields.' );
		}

		$normalized      = array();
		$kind_field_keys = array();
		foreach ( $this->kinds[ $kind ]->fields as $field ) {
			$kind_field_keys[ $field->key ] = true;
			$raw                            = $configuration[ $field->key ] ?? '';
			if ( ! is_string( $raw ) || 1 === preg_match( '/[\x00-\x1F\x7F]/', $raw ) ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Closed reason and fixed administrator-safe copy verified by InvalidCredentialInput.
				throw new InvalidCredentialInput( InvalidCredentialInput::INVALID_CONFIGURATION, 'Credential configuration fields must be single-line text without control characters.' );
			}
			$value = trim( $raw, ' ' );
			if ( $field->required && '' === $value ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Closed reason and fixed administrator-safe copy verified by InvalidCredentialInput.
				throw new InvalidCredentialInput( InvalidCredentialInput::INVALID_CONFIGURATION, 'Enter all required credential settings and try again.' );
			}
			if ( 'url' === $field->type && '' !== $value ) {
				$canonical_url = self::normalize_https_base_url( $value );
				if ( null === $canonical_url ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Closed reason and fixed administrator-safe copy verified by InvalidCredentialInput.
					throw new InvalidCredentialInput( InvalidCredentialInput::INVALID_CONFIGURATION, 'Enter a valid HTTPS URL without credentials or query parameters.' );
				}
				$value = $canonical_url;
			}
			$normalized[ $field->key ] = $value;
		}

		$validated = null !== $this->host_validator ? ( $this->host_validator )( $kind, $normalized ) : null;
		if ( null !== $validated ) {
			$normalized = self::validate_host_configuration( $validated, $kind_field_keys );
		}

		return array(
			'label'         => $label,
			'kind'          => $kind,
			'configuration' => $normalized,
			'secret'        => $secret,
		);
	}

	/** @return list<string> */
	public function get_constant_names(): array {
		return $this->constant_names;
	}

	/**
	 * @param array<string, mixed> $constants
	 * @return array{label: string, kind: string, configuration: array<string, mixed>, secret: string}|null
	 */
	public function credential_from_constants( #[\SensitiveParameter] array $constants ): ?array {
		return null === $this->from_constants ? null : ( $this->from_constants )( $constants );
	}

	/**
	 * @param array<string, mixed> $metadata
	 * @throws InvalidCredentialInput When submitted credential material violates host rules.
	 */
	public function validate_submitted_credential( array $metadata, #[\SensitiveParameter] string $secret ): void {
		if ( null !== $this->submission_validator ) {
			( $this->submission_validator )( $metadata, $secret );
		}
	}

	/**
	 * Normalize a canonical HTTPS base URL allowing an optional clean subpath prefix (e.g. `https://example.com/gitlab`).
	 */
	private static function normalize_https_base_url( string $value ): ?string {
		if ( '' === $value || strlen( $value ) > 2048 || 1 !== preg_match( '//u', $value ) || 1 === preg_match( '/[\x00-\x20\x7F\\\\]/', $value ) ) {
			return null;
		}
		if ( false === filter_var( $value, FILTER_VALIDATE_URL ) ) {
			return null;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Standalone Support SDK helper operates without requiring WordPress bootstrap.
		$parts = parse_url( $value );
		if ( ! is_array( $parts )
			|| 'https' !== strtolower( (string) ( $parts['scheme'] ?? '' ) )
			|| '' === ( $parts['host'] ?? '' )
			|| isset( $parts['user'] )
			|| isset( $parts['pass'] )
			|| isset( $parts['query'] )
			|| isset( $parts['fragment'] )
		) {
			return null;
		}
		$port = $parts['port'] ?? null;
		if ( null !== $port && ( $port < 1 || $port > 65535 ) ) {
			return null;
		}
		$origin   = 'https://' . strtolower( $parts['host'] ) . ( null === $port || 443 === $port ? '' : ':' . $port );
		$raw_path = (string) ( $parts['path'] ?? '' );
		if ( '' === $raw_path || '/' === $raw_path ) {
			return $origin;
		}
		$trimmed_path = rtrim( $raw_path, '/' );
		if ( '' === $trimmed_path || str_contains( $trimmed_path, '//' ) ) {
			return null;
		}
		$segments = explode( '/', ltrim( $trimmed_path, '/' ) );
		foreach ( $segments as $segment ) {
			$decoded = rawurldecode( $segment );
			if ( '' === $segment || '.' === $segment || '..' === $segment || '.' === $decoded || '..' === $decoded || str_contains( $decoded, '/' ) || str_contains( $decoded, '\\' ) || 1 === preg_match( '/[\x00-\x1F\x7F]/', $decoded ) ) {
				return null;
			}
		}

		return $origin . '/' . implode( '/', $segments );
	}

	/**
	 * @param array<array-key, mixed> $validated
	 * @param array<string, true>     $allowed_keys
	 * @return array<string, string>
	 */
	private static function validate_host_configuration( array $validated, array $allowed_keys ): array {
		$clean = array();
		foreach ( $validated as $key => $value ) {
			if ( ! is_string( $key ) || ! isset( $allowed_keys[ $key ] ) || ! is_string( $value ) || 1 === preg_match( '/[\x00-\x1F\x7F]/', $value ) ) {
				throw new RuntimeException( 'Credential host validator returned an invalid configuration.' );
			}
			$clean[ $key ] = $value;
		}

		return $clean;
	}

	private function required_clean_string( mixed $value, string $name ): string {
		if ( ! is_string( $value ) || 1 === preg_match( '/[\x00-\x1F\x7F]/', $value ) || '' === trim( $value, ' ' ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed internal field name in domain policy exception; never rendered directly.
			throw new RuntimeException( $name . ' must be a non-empty string.' );
		}

		return trim( $value, ' ' );
	}
}
