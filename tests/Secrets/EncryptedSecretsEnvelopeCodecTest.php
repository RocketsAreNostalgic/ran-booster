<?php

declare(strict_types=1);

namespace RAN\Tests\Secrets;

// Native JSON and base64 calls inspect the exact pure codec wire format.

use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\Secrets\EncryptedSecretsEnvelopeCodec;
use RuntimeException;

/**
 * Verifies canonical envelope encoding, AEAD authentication, redaction, and size bounds.
 */
#[CoversClass( EncryptedSecretsEnvelopeCodec::class )]
final class EncryptedSecretsEnvelopeCodecTest extends TestCase {

	private const KEY       = '12345678901234567890123456789012';
	private const WRONG_KEY = 'abcdefghijklmnopqrstuvwxyzABCDEF';
	private const PLAINTEXT = '{"schema_version":2,"credentials":{"gh":{"profile":{"secret":"sentinel-plaintext-secret"}}},"webhooks":{}}';

	private EncryptedSecretsEnvelopeCodec $codec;

	#[Before]
	protected function set_up(): void {
		if ( ! extension_loaded( 'sodium' ) ) {
			self::markTestSkipped( 'The Sodium extension is required for envelope codec tests.' );
		}

		$this->codec = new EncryptedSecretsEnvelopeCodec();
	}

	public function test_round_trip_uses_canonical_envelope_without_plaintext(): void {
		$envelope = $this->codec->encrypt( self::PLAINTEXT, self::KEY );
		$decoded  = json_decode( $envelope, true, 4, JSON_THROW_ON_ERROR );

		self::assertSame( self::PLAINTEXT, $this->codec->decrypt( $envelope, self::KEY ) );
		self::assertStringEndsWith( "\n", $envelope );
		self::assertStringNotContainsString( self::PLAINTEXT, $envelope );
		self::assertStringNotContainsString( 'sentinel-plaintext-secret', $envelope );
		self::assertSame(
			array( 'format', 'version', 'algorithm', 'nonce', 'ciphertext' ),
			array_keys( $decoded )
		);
		self::assertSame( EncryptedSecretsEnvelopeCodec::FORMAT, $decoded['format'] );
		self::assertSame( EncryptedSecretsEnvelopeCodec::VERSION, $decoded['version'] );
		self::assertSame( EncryptedSecretsEnvelopeCodec::ALGORITHM, $decoded['algorithm'] );

		$nonce      = self::decode_base64( $decoded['nonce'] );
		$ciphertext = self::decode_base64( $decoded['ciphertext'] );
		self::assertSame( self::encode_base64( $nonce ), $decoded['nonce'] );
		self::assertSame( self::encode_base64( $ciphertext ), $decoded['ciphertext'] );
	}

	public function test_every_write_uses_afresh_nonce(): void {
		$first  = $this->codec->encrypt( self::PLAINTEXT, self::KEY );
		$second = $this->codec->encrypt( self::PLAINTEXT, self::KEY );

		self::assertNotSame( $first, $second );
		self::assertSame( self::PLAINTEXT, $this->codec->decrypt( $first, self::KEY ) );
		self::assertSame( self::PLAINTEXT, $this->codec->decrypt( $second, self::KEY ) );
	}

	#[DataProvider( 'non_canonical_envelope_provider' )]
	public function test_non_canonical_envelope_forms_are_rejected( callable $mutate ): void {
		$invalid = $mutate( $this->codec->encrypt( self::PLAINTEXT, self::KEY ) );

		$this->expectException( RuntimeException::class );
		$this->codec->decrypt( $invalid, self::KEY );
	}

	/** @return array<string, array{callable(string): string}> */
	public static function non_canonical_envelope_provider(): array {
		return array(
			'missing field'           => array(
				static function ( string $json ): string {
					$value = json_decode( $json, true, 4, JSON_THROW_ON_ERROR );
					unset( $value['algorithm'] );

					return self::encode_json( $value ) . "\n";
				},
			),
			'additional field'        => array(
				static function ( string $json ): string {
					$value          = json_decode( $json, true, 4, JSON_THROW_ON_ERROR );
					$value['extra'] = true;

					return self::encode_json( $value ) . "\n";
				},
			),
			'reordered fields'        => array(
				static function ( string $json ): string {
					$value = json_decode( $json, true, 4, JSON_THROW_ON_ERROR );

					return self::encode_json(
						array(
							'version'    => $value['version'],
							'format'     => $value['format'],
							'algorithm'  => $value['algorithm'],
							'nonce'      => $value['nonce'],
							'ciphertext' => $value['ciphertext'],
						)
					) . "\n";
				},
			),
			'leading whitespace'      => array( static fn( string $json ): string => ' ' . $json ),
			'crlf ending'             => array( static fn( string $json ): string => rtrim( $json, "\n" ) . "\r\n" ),
			'missing final line feed' => array( static fn( string $json ): string => rtrim( $json, "\n" ) ),
			'duplicate field'         => array(
				static fn( string $json ): string => preg_replace(
					'/^\\{/',
					'{"format":"ran-booster-encrypted-secrets",',
					$json,
					1
				) ?? '',
			),
			'wrong format'            => array( static fn( string $json ): string => str_replace( EncryptedSecretsEnvelopeCodec::FORMAT, 'wrong-format', $json ) ),
			'wrong version'           => array( static fn( string $json ): string => str_replace( '"version":1', '"version":2', $json ) ),
			'float version'           => array( static fn( string $json ): string => str_replace( '"version":1', '"version":1.0', $json ) ),
			'wrong algorithm'         => array( static fn( string $json ): string => str_replace( EncryptedSecretsEnvelopeCodec::ALGORITHM, 'wrong-algorithm', $json ) ),
			'invalid utf8'            => array( static fn( string $json ): string => substr( $json, 0, -2 ) . "\xFF\n" ),
		);
	}

	#[DataProvider( 'invalid_base64_provider' )]
	public function test_non_canonical_base64_and_nonce_lengths_are_rejected( string $field, callable $mutate ): void {
		$value           = json_decode( $this->codec->encrypt( self::PLAINTEXT, self::KEY ), true, 4, JSON_THROW_ON_ERROR );
		$value[ $field ] = $mutate( $value[ $field ] );
		$invalid         = self::encode_json( $value ) . "\n";

		$this->expectException( RuntimeException::class );
		$this->codec->decrypt( $invalid, self::KEY );
	}

	/** @return array<string, array{string, callable(string): string}> */
	public static function invalid_base64_provider(): array {
		return array(
			'invalid alphabet'  => array( 'nonce', static fn( string $value ): string => '!' . substr( $value, 1 ) ),
			'extra padding'     => array( 'nonce', static fn( string $value ): string => $value . '=' ),
			'whitespace'        => array( 'ciphertext', static fn( string $value ): string => $value . ' ' ),
			'url-safe alphabet' => array( 'ciphertext', static fn( string $value ): string => '-' . substr( $value, 1 ) ),
			'short nonce'       => array( 'nonce', static fn(): string => self::encode_base64( 'short' ) ),
			'short ciphertext'  => array( 'ciphertext', static fn(): string => self::encode_base64( 'short' ) ),
		);
	}

	public function test_tamper_and_wrong_key_fail_authentication(): void {
		$envelope = $this->codec->encrypt( self::PLAINTEXT, self::KEY );
		$tampered = self::flip_envelope_field_byte( $envelope, 'ciphertext', 0 );

		foreach ( array(
			$tampered => self::KEY,
			$envelope => self::WRONG_KEY,
		) as $document => $key ) {
			try {
				$this->codec->decrypt( $document, $key );
				self::fail( 'Tamper and wrong-key reads must fail.' );
			} catch ( RuntimeException $exception ) {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- The trace is inspected only to prove secret redaction.
				$trace_arguments = var_export( $exception->getTrace()[0]['args'] ?? array(), true );
				foreach ( array( self::PLAINTEXT, self::KEY, self::WRONG_KEY ) as $secret ) {
					self::assertStringNotContainsString( $secret, $exception->getMessage() );
					self::assertStringNotContainsString( $secret, $trace_arguments );
				}
			}
		}
	}

	#[DataProvider( 'authenticated_byte_mutation_provider' )]
	public function test_valid_length_nonce_ciphertext_and_tag_mutations_fail_authentication(
		string $field,
		int $offset
	): void {
		$mutated = self::flip_envelope_field_byte(
			$this->codec->encrypt( self::PLAINTEXT, self::KEY ),
			$field,
			$offset
		);

		$this->expectException( RuntimeException::class );
		$this->codec->decrypt( $mutated, self::KEY );
	}

	/** @return array<string, array{string, int}> */
	public static function authenticated_byte_mutation_provider(): array {
		return array(
			'nonce byte'      => array( 'nonce', 0 ),
			'ciphertext byte' => array( 'ciphertext', 0 ),
			'final tag byte'  => array( 'ciphertext', -1 ),
		);
	}

	public function test_changed_additional_authenticated_data_cannot_decrypt_the_envelope(): void {
		$value      = json_decode( $this->codec->encrypt( self::PLAINTEXT, self::KEY ), true, 4, JSON_THROW_ON_ERROR );
		$nonce      = self::decode_base64( $value['nonce'] );
		$ciphertext = self::decode_base64( $value['ciphertext'] );

		self::assertFalse(
			sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(
				$ciphertext,
				EncryptedSecretsEnvelopeCodec::AAD . ':changed',
				$nonce,
				self::KEY
			)
		);
	}

	public function test_wrong_length_keys_are_rejected(): void {
		foreach ( array( '', 'short', str_repeat( 'x', 33 ) ) as $key ) {
			try {
				$this->codec->encrypt( self::PLAINTEXT, $key );
				self::fail( 'A wrong-length encryption key must fail.' );
			} catch ( RuntimeException $exception ) {
				if ( '' !== $key ) {
					self::assertStringNotContainsString( $key, $exception->getMessage() );
				}
			}
		}
	}

	public function test_envelope_and_plaintext_size_bounds_are_enforced(): void {
		try {
			$this->codec->encrypt( str_repeat( 'x', EncryptedSecretsEnvelopeCodec::MAX_BYTES + 1 ), self::KEY );
			self::fail( 'An oversized plaintext must fail.' );
		} catch ( RuntimeException ) {
			self::addToAssertionCount( 1 );
		}
		try {
			$this->codec->encrypt( str_repeat( 'x', 800000 ), self::KEY );
			self::fail( 'A plaintext whose encoded envelope exceeds the limit must fail.' );
		} catch ( RuntimeException ) {
			self::addToAssertionCount( 1 );
		}

		$this->expectException( RuntimeException::class );
		$this->codec->decrypt( str_repeat( 'x', EncryptedSecretsEnvelopeCodec::MAX_BYTES + 1 ), self::KEY );
	}

	private static function flip_envelope_field_byte( string $envelope, string $field, int $offset ): string {
		$value            = json_decode( $envelope, true, 4, JSON_THROW_ON_ERROR );
		$bytes            = self::decode_base64( $value[ $field ] );
		$offset           = $offset < 0 ? strlen( $bytes ) + $offset : $offset;
		$bytes[ $offset ] = chr( ord( $bytes[ $offset ] ) ^ 1 );
		$value[ $field ]  = self::encode_base64( $bytes );

		return self::encode_json( $value ) . "\n";
	}

	private static function decode_base64( string $value ): string {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Exercise the exact base64 representation of the encrypted envelope/key contract, including malformed inputs.
		$decoded = base64_decode( $value, true );
		self::assertIsString( $decoded );

		return $decoded;
	}

	private static function encode_base64( string $bytes ): string {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Exercise and verify the exact canonical base64 representation of the encrypted envelope contract.
		return base64_encode( $bytes );
	}

	private static function encode_json( mixed $value, int $flags = JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES ): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Preserve native JSON bytes for the isolated fixture assertion without loading WordPress.
		return (string) json_encode( $value, $flags | JSON_THROW_ON_ERROR );
	}
}
