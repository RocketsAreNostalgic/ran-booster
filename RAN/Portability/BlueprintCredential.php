<?php
/**
 * Immutable validated credential record carried inside a sealed Transporter Blueprint.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Portability;

use InvalidArgumentException;
use RAN\RepositoryProvider\ProviderCode;

/** A normalized, source-ID-free credential carried only inside an encrypted blueprint. */
final readonly class BlueprintCredential {
	private \SensitiveParameterValue $secret;

	/**
	 * @param array<string, mixed> $configuration
	 * @param list<array{type:string,identifier:string}> $packages
	 */
	public function __construct(
		public string $provider,
		public string $label,
		public string $kind,
		public array $configuration,
		#[\SensitiveParameter] string $secret,
		public array $packages,
		public bool $public_lookup = false
	) {
		$this->secret = new \SensitiveParameterValue( $secret );
		ProviderCode::parse( $provider );
		if ( ! self::text( $label, 160 ) || ! self::text( $kind, 64 ) || ! self::text( $secret, 4096 )
			|| ( array() !== $configuration && array_is_list( $configuration ) )
			|| ( array() === $packages && ! $public_lookup ) || count( $packages ) > PackageBlueprint::MAX_PACKAGES ) {
			throw new InvalidArgumentException( 'The portability credential record is invalid.' );
		}
		self::canonical_configuration( $configuration );
		$identities = array();
		foreach ( $packages as $package ) {
			if ( ! is_array( $package ) || array_keys( $package ) !== array( 'type', 'identifier' )
				|| ! is_string( $package['type'] ) || ! in_array( $package['type'], array( 'plugin', 'theme' ), true )
				|| ! is_string( $package['identifier'] ) || ! self::text( $package['identifier'], 255 )
				|| isset( $identities[ $package['type'] . "\0" . $package['identifier'] ] ) ) {
				throw new InvalidArgumentException( 'The portability credential record is invalid.' );
			}
			$identities[ $package['type'] . "\0" . $package['identifier'] ] = true;
		}
	}

	/** @param array<string, mixed> $record */
	public static function from_array( #[\SensitiveParameter] array $record ): self {
		$lookup = array_key_exists( 'public_lookup', $record );
		if ( array_keys( $record ) !== array_merge( array( 'provider', 'label', 'kind', 'configuration', 'secret', 'packages' ), $lookup ? array( 'public_lookup' ) : array() )
			|| ( $lookup && true !== $record['public_lookup'] ) || ! is_string( $record['provider'] ) || ! is_string( $record['label'] ) || ! is_string( $record['kind'] )
			|| ! is_array( $record['configuration'] )
			|| ! is_string( $record['secret'] ) || ! is_array( $record['packages'] ) || ! array_is_list( $record['packages'] ) ) {
			throw new InvalidArgumentException( 'The portability credential record is invalid.' );
		}

		$configuration = array();
		foreach ( $record['configuration'] as $key => $value ) {
			if ( ! is_string( $key ) ) {
				throw new InvalidArgumentException( 'The portability credential record is invalid.' );
			}
			$configuration[ $key ] = $value;
		}

		return new self( $record['provider'], $record['label'], $record['kind'], $configuration, $record['secret'], $record['packages'], $lookup );
	}

	/**
	 * Deliberately returns plaintext credential material for Blueprint processing. The lookup role appears only when held.
	 *
	 * @return array{provider:string,label:string,kind:string,configuration:array<string,mixed>|object,secret:string,packages:list<array{type:string,identifier:string}>,public_lookup?:true}
	 */
	public function to_array(): array {
		$configuration = self::canonical_configuration( $this->configuration );
		$packages      = $this->packages;
		usort( $packages, static fn( array $left, array $right ): int => strcmp( $left['type'] . "\0" . $left['identifier'], $right['type'] . "\0" . $right['identifier'] ) );

		return array(
			'provider'      => $this->provider,
			'label'         => $this->label,
			'kind'          => $this->kind,
			'configuration' => array() === $configuration ? (object) array() : $configuration,
			'secret'        => $this->reveal_secret(),
			'packages'      => $packages,
		) + ( $this->public_lookup ? array( 'public_lookup' => true ) : array() );
	}

	public function reveal_secret(): string {
		/** @var string $secret The constructor only wraps validated string secret material. */
		$secret = $this->secret->getValue();

		return $secret;
	}

	private static function text( string $value, int $maximum ): bool {
		return '' !== $value && trim( $value ) === $value && strlen( $value ) <= $maximum && 1 === preg_match( '//u', $value ) && ! preg_match( '/[\x00-\x1F\x7F]/', $value );
	}

	/**
	 * @param array<string, mixed> $configuration
	 * @return array<string, mixed>
	 */
	private static function canonical_configuration( array $configuration ): array {
		$nodes = 0;
		/** @var array<string, mixed> $result */
		$result = self::canonical_value( $configuration, 0, $nodes );

		return $result;
	}

	private static function canonical_value( mixed $value, int $depth, int &$nodes ): mixed {
		if ( ++$nodes > 128 || $depth > 4 ) {
			throw new InvalidArgumentException( 'The portability credential record is invalid.' );
		}
		if ( is_string( $value ) ) {
			if ( strlen( $value ) > 512 || 1 !== preg_match( '//u', $value ) || preg_match( '/[\x00-\x1F\x7F]/', $value ) ) {
				throw new InvalidArgumentException( 'The portability credential record is invalid.' );
			}
			return $value;
		}
		if ( null === $value || is_bool( $value ) || is_int( $value ) || ( is_float( $value ) && is_finite( $value ) ) ) {
			return $value;
		}
		if ( ! is_array( $value ) || count( $value ) > 16 ) {
			throw new InvalidArgumentException( 'The portability credential record is invalid.' );
		}
		$list   = array_is_list( $value );
		$result = array();
		foreach ( $value as $key => $item ) {
			if ( ! $list && ( ! is_string( $key ) || ! self::text( $key, 64 ) ) ) {
				throw new InvalidArgumentException( 'The portability credential record is invalid.' );
			}
			$result[ $key ] = self::canonical_value( $item, $depth + 1, $nodes );
		}
		if ( ! $list ) {
			ksort( $result, SORT_STRING );
		}

		return $result;
	}
}
