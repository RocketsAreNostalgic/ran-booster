<?php
/**
 * Immutable canonical Transporter Blueprint document for managed packages and optional credentials.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Portability;

use InvalidArgumentException;
use JsonException;

/**
 * Immutable, canonical portability blueprint document for packages and optional credentials.
 *
 * Credentials are ordered by strict byte-level comparison of their canonical non-secret records,
 * and `artifact_identity()` hashes the canonical blueprint with credential secrets omitted so
 * derived portable credential IDs never depend on secret material.
 */
final class PackageBlueprint {

	public const FORMAT          = 'ran-booster-package-blueprint';
	public const VERSION         = 3;
	public const MAX_BYTES       = 262144;
	public const MAX_PACKAGES    = 128;
	public const MAX_CREDENTIALS = 128;

	/** @var list<BlueprintPackage> */
	public readonly array $packages;

	/** @var list<BlueprintCredential> */
	public readonly array $credentials;

	private ?string $imported_artifact_identity = null;

	/**
	 * @param array<array-key, mixed> $packages
	 * @param array<array-key, mixed> $credentials
	 */
	public function __construct( array $packages, #[\SensitiveParameter] array $credentials = array() ) {
		if ( ! array_is_list( $packages ) || ! array_is_list( $credentials ) || count( $packages ) > self::MAX_PACKAGES || count( $credentials ) > self::MAX_CREDENTIALS ) {
			throw new InvalidArgumentException( 'The portability blueprint is invalid.' );
		}
		$identities = array();
		foreach ( $packages as $package ) {
			$key = $package instanceof BlueprintPackage ? $package->type . "\0" . $package->identifier : '';
			if ( ! $package instanceof BlueprintPackage || isset( $identities[ $key ] ) ) {
				throw new InvalidArgumentException( 'The portability blueprint is invalid.' );
			}
			$identities[ $key ] = $package->provider;
		}
		$associated = array();
		$materials  = array();
		$lookups    = array();
		foreach ( $credentials as $credential ) {
			if ( ! $credential instanceof BlueprintCredential ) {
				throw new InvalidArgumentException( 'The portability blueprint is invalid.' );
			}
			$material = $credential->to_array();
			// One record carries a dual-use credential, so the lookup role is not part of its material.
			unset( $material['packages'], $material['public_lookup'] );
			$fingerprint = hash( 'sha256', self::canonical_json_bytes( $material ) );
			// At most one credential per provider carries the lookup role.
			if ( isset( $materials[ $fingerprint ] ) || ( $credential->public_lookup && isset( $lookups[ $credential->provider ] ) ) ) {
				throw new InvalidArgumentException( 'The portability blueprint is invalid.' );
			}
			$materials[ $fingerprint ] = true;
			if ( $credential->public_lookup ) {
				$lookups[ $credential->provider ] = true;
			}
			foreach ( $credential->packages as $package ) {
				$key = $package['type'] . "\0" . $package['identifier'];
				if ( ( $identities[ $key ] ?? null ) !== $credential->provider || isset( $associated[ $key ] ) ) {
					throw new InvalidArgumentException( 'The portability blueprint is invalid.' );
				}
				$associated[ $key ] = true;
			}
		}
		$this->packages    = $packages;
		$this->credentials = $credentials;
	}

	public static function from_json( #[\SensitiveParameter] string $json ): self {
		if ( '' === $json || strlen( $json ) > self::MAX_BYTES || 1 !== preg_match( '//u', $json ) ) {
			throw new InvalidArgumentException( 'The portability blueprint is invalid.' );
		}
		try {
			$data = json_decode( $json, true, 16, JSON_THROW_ON_ERROR );
		} catch ( JsonException ) {
			throw new InvalidArgumentException( 'The portability blueprint is invalid.' );
		}
		// Credentials travel only in sealed archives, which hold V2 or V3; a V1 document carrying credentials is refused.
		if ( ! is_array( $data ) || ( count( $data ) !== 4 || array_diff( array( 'format', 'version', 'packages', 'credentials' ), array_keys( $data ) ) ) || self::FORMAT !== $data['format'] || ! in_array( $data['version'], array( 1, 2, self::VERSION ), true ) || ! is_array( $data['packages'] ) || ! array_is_list( $data['packages'] ) || ! is_array( $data['credentials'] ) || ! array_is_list( $data['credentials'] )
			|| ( 1 === $data['version'] && array() !== $data['credentials'] ) ) {
			throw new InvalidArgumentException( 'The portability blueprint is invalid.' );
		}
		$legacy      = 1 === $data['version'];
		$credentials = array();
		foreach ( $data['credentials'] as $record ) {
			if ( ! is_array( $record ) ) {
				throw new InvalidArgumentException( 'The portability blueprint is invalid.' );
			}
			$keys = array( 'provider', 'label', 'kind', 'configuration', 'secret', 'packages' );
			// Only V3 carries the lookup role; V2 records keep their exact shape.
			if ( self::VERSION === $data['version'] && array_key_exists( 'public_lookup', $record ) ) {
				$keys[] = 'public_lookup';
			}
			if ( count( $record ) !== count( $keys ) || array_diff( $keys, array_keys( $record ) ) || ! is_array( $record['packages'] ) ) {
				throw new InvalidArgumentException( 'The portability blueprint is invalid.' );
			}
			$record = array_replace( array_fill_keys( $keys, null ), $record );
			foreach ( $record['packages'] as &$identity ) {
				if ( ! is_array( $identity ) || count( $identity ) !== 2 || ! isset( $identity['type'], $identity['identifier'] ) ) {
					throw new InvalidArgumentException( 'The portability blueprint is invalid.' );
				}
				$identity = array(
					'type'       => $identity['type'],
					'identifier' => $identity['identifier'],
				);
			}
			unset( $identity );
			$credentials[] = BlueprintCredential::from_array( $record );
		}
		$blueprint = new self(
			array_map(
				static function ( mixed $record ) use ( $legacy ): BlueprintPackage {
					if ( ! is_array( $record ) ) {
						throw new InvalidArgumentException( 'The portability blueprint is invalid.' );
					}
					if ( $legacy ) {
						if ( array_keys( $record ) !== array( 'type', 'identifier', 'display_name', 'provider', 'provider_repository_id', 'repository', 'branch', 'subdirectory' ) ) {
							throw new InvalidArgumentException( 'The portability blueprint is invalid.' );
						}
						$record['source'] = array(
							'kind'         => 'branch',
							'branch'       => $record['branch'],
							'subdirectory' => $record['subdirectory'],
						);
						unset( $record['branch'], $record['subdirectory'] );
					}
					return BlueprintPackage::from_array( $record );
				},
				$data['packages']
			),
			$credentials
		);

		if ( ! hash_equals( $blueprint->encode( $data['version'] ), $json )
			&& ! hash_equals( $blueprint->encode( $data['version'], true, true ), $json ) ) {
			throw new InvalidArgumentException( 'The portability blueprint is invalid.' );
		}
		$blueprint->imported_artifact_identity = hash( 'sha256', $blueprint->encode( $data['version'], false ) );

		return $blueprint;
	}

	public function canonical_json(): string {
		return $this->encode( self::VERSION );
	}

	/** Returns a deterministic SHA-256 identity over the canonical blueprint without credential secrets. */
	public function artifact_identity(): string {
		// Normalizing an imported V1 or V2 document must not change its target credential IDs.
		return $this->imported_artifact_identity ?? hash( 'sha256', $this->encode( self::VERSION, false ) );
	}

	private function encode( int $version, bool $include_secrets = true, bool $legacy_order = false ): string {
		$legacy   = 1 === $version;
		$packages = $this->packages;
		if ( $legacy_order && $include_secrets ) {
			usort( $packages, static fn( BlueprintPackage $left, BlueprintPackage $right ): int => array( $left->type, $left->identifier ) <=> array( $right->type, $right->identifier ) );
			$credential_records = array_map(
				static function ( BlueprintCredential $credential ): array {
					$record   = $credential->to_array();
					$bindings = $credential->packages;
					usort( $bindings, static fn( array $left, array $right ): int => array( $left['type'], $left['identifier'] ) <=> array( $right['type'], $right['identifier'] ) );
					$record['packages'] = $bindings;

					return $record;
				},
				$this->credentials
			);
			usort( $credential_records, static fn( array $left, array $right ): int => $left <=> $right );
		} else {
			usort( $packages, static fn( BlueprintPackage $left, BlueprintPackage $right ): int => strcmp( $left->type . "\0" . $left->identifier, $right->type . "\0" . $right->identifier ) );
			$encoded_credentials = array_map(
				static function ( BlueprintCredential $credential ) use ( $include_secrets ): array {
					$record = $credential->to_array();
					$public = array_diff_key( $record, array( 'secret' => true ) );

					return array(
						'order_key' => self::canonical_json_bytes( $public ),
						'record'    => $include_secrets ? $record : $public,
					);
				},
				$this->credentials
			);
			usort( $encoded_credentials, static fn( array $left, array $right ): int => strcmp( $left['order_key'], $right['order_key'] ) );
			$credential_records = array_column( $encoded_credentials, 'record' );
		}
		$records = array_map( static fn( BlueprintPackage $package ): array => $package->to_array(), $packages );
		foreach ( $records as $index => &$record ) {
			$requirements = $packages[ $index ]->requirements;
			if ( null !== $requirements ) {
				foreach ( array( 'observed_identity', 'declarations' ) as $key ) {
					if ( array() === $requirements[ $key ] ) {
						$requirements[ $key ] = (object) array();
					}
				}
				$record['requirements'] = $requirements;
			}
		}
		unset( $record );
		if ( $legacy ) {
			foreach ( $records as $index => &$record ) {
				unset( $record['source'] );
				$record['branch']       = $packages[ $index ]->branch;
				$record['subdirectory'] = $packages[ $index ]->subdirectory;
			}
			unset( $record );
		}
		$document = array(
			'format'      => self::FORMAT,
			'version'     => $version,
			'packages'    => $records,
			'credentials' => $credential_records,
		);
		try {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Canonical archive identity requires native throwing JSON encoding outside WordPress.
			$json = json_encode( $legacy ? $document : self::sort_keys( $document ), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
			if ( strlen( $json ) > self::MAX_BYTES ) {
				throw new InvalidArgumentException( 'The portability blueprint is invalid.' );
			}

			return $json;
		} catch ( JsonException ) {
			throw new InvalidArgumentException( 'The portability blueprint is invalid.' );
		}
	}

	/** @param array<string, mixed> $record */
	private static function canonical_json_bytes( #[\SensitiveParameter] array $record ): string {
		try {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Pure canonical contract with exceptions enabled.
			return json_encode( self::sort_keys( $record ), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		} catch ( JsonException ) {
			throw new InvalidArgumentException( 'The portability blueprint is invalid.' );
		}
	}

	private static function sort_keys( mixed $value ): mixed {
		if ( ! is_array( $value ) ) {
			return $value;
		}
		foreach ( $value as &$item ) {
			$item = self::sort_keys( $item );
		}
		unset( $item );
		if ( ! array_is_list( $value ) ) {
			ksort( $value, SORT_STRING );
		}
		return $value;
	}
}
