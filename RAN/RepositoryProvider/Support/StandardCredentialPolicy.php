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
			$trimmed = trim( $name );
			if ( '' === $trimmed || 1 === preg_match( '/[\x00-\x1F\x7F]/', $trimmed ) ) {
				throw new InvalidArgumentException( 'Credential constant names must be non-empty strings without control characters.' );
			}
			$validated_constants[ $trimmed ] = true;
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

		$normalized = array();
		foreach ( $this->kinds[ $kind ]->fields as $field ) {
			$raw = $configuration[ $field->key ] ?? '';
			if ( ! is_string( $raw ) || 1 === preg_match( '/[\x00-\x1F\x7F]/', $raw ) ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Closed reason and fixed administrator-safe copy verified by InvalidCredentialInput.
				throw new InvalidCredentialInput( InvalidCredentialInput::INVALID_CONFIGURATION, 'Credential configuration fields must be single-line text without control characters.' );
			}
			$value = trim( $raw, ' ' );
			if ( $field->required && '' === $value ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Closed reason and fixed administrator-safe copy verified by InvalidCredentialInput.
				throw new InvalidCredentialInput( InvalidCredentialInput::INVALID_CONFIGURATION, 'Enter all required credential settings and try again.' );
			}
			$normalized[ $field->key ] = $value;
		}

		$validated = null !== $this->host_validator ? ( $this->host_validator )( $kind, $normalized ) : null;

		return array(
			'label'         => $label,
			'kind'          => $kind,
			'configuration' => is_array( $validated ) ? $validated : $normalized,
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

	private function required_clean_string( mixed $value, string $name ): string {
		if ( ! is_string( $value ) || 1 === preg_match( '/[\x00-\x1F\x7F]/', $value ) || '' === trim( $value, ' ' ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed internal field name in domain policy exception; never rendered directly.
			throw new RuntimeException( $name . ' must be a non-empty string.' );
		}

		return trim( $value, ' ' );
	}
}
