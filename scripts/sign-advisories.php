<?php
/**
 * Ed25519 (libsodium) signing and verification CLI for RAN Booster security advisories.
 *
 * Reads the private signing key exclusively from the `RAN_BOOSTER_ADVISORIES_SIGNING_KEY`
 * environment variable (never CLI arguments), validates every advisory against Core's closed
 * schema and `action_url` pinning rules, signs the canonical payload, and self-verifies the
 * resulting `advisories.json` document before writing it to disk.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Tooling;

use DateTimeImmutable;
use DateTimeZone;
use JsonException;
use RAN\Advisories\AdvisoryVerifier;
use RuntimeException;

require_once dirname( __DIR__ ) . '/RAN/Advisories/AdvisorySeverity.php';
require_once dirname( __DIR__ ) . '/RAN/Advisories/AdvisoryVerifier.php';

/**
 * Signs and verifies `advisories.json` documents using Core's exact canonicalization and verifier.
 */
final class AdvisorySigner {

	public const string SOURCE_SCHEMA      = 'ran-booster-advisories-source';
	public const int SOURCE_SCHEMA_VERSION = 1;
	public const string DEFAULT_KEY_ID     = 'advisory-primary-2026';
	public const int DEFAULT_VALIDITY_DAYS = 75;
	public const string ENV_SIGNING_KEY    = 'RAN_BOOSTER_ADVISORIES_SIGNING_KEY';

	/**
	 * Sign a source manifest JSON string and return the verified, pretty-printed `advisories.json`.
	 *
	 * @param array<string, string>|null $public_keys Optional public-key map override for isolated tests.
	 * @throws RuntimeException When signing input, key material, validity window, or self-verification fails.
	 */
	public static function sign_source_json(
		string $source_json,
		#[\SensitiveParameter] string $signing_key_b64,
		int $sequence,
		string $key_id = self::DEFAULT_KEY_ID,
		int $validity_days = self::DEFAULT_VALIDITY_DAYS,
		?int $issued_at_ts = null,
		?array $public_keys = null
	): string {
		if ( ! extension_loaded( 'sodium' ) || ! function_exists( 'sodium_crypto_sign_detached' ) ) {
			throw new RuntimeException( 'The PHP Sodium extension is required to sign advisories.' );
		}
		if ( $sequence < 1 ) {
			throw new RuntimeException( 'Advisory sequence must be a positive integer.' );
		}
		if ( $validity_days < 60 || $validity_days > 90 ) {
			throw new RuntimeException( 'Validity window must be between 60 and 90 days.' );
		}

		$keys = $public_keys ?? AdvisoryVerifier::PINNED_PUBLIC_KEYS;
		if ( ! isset( $keys[ $key_id ] ) ) {
			throw new RuntimeException( 'Unknown advisory signing key_id.' );
		}

		try {
			$source = json_decode( $source_json, true, 16, JSON_THROW_ON_ERROR );
		} catch ( JsonException ) {
			throw new RuntimeException( 'Source advisories file is not valid JSON.' );
		}
		if ( ! is_array( $source )
			|| self::SOURCE_SCHEMA !== ( $source['schema'] ?? null )
			|| self::SOURCE_SCHEMA_VERSION !== ( $source['schema_version'] ?? null )
			|| ! is_array( $source['advisories'] ?? null )
			|| ! array_is_list( $source['advisories'] )
		) {
			throw new RuntimeException( 'Source advisories file does not match the required source schema.' );
		}

		$now_ts     = $issued_at_ts ?? time();
		$utc        = new DateTimeZone( 'UTC' );
		$issued_at  = ( new DateTimeImmutable( '@' . $now_ts ) )->setTimezone( $utc )->format( 'Y-m-d\TH:i:s\Z' );
		$expires_at = ( new DateTimeImmutable( '@' . ( $now_ts + ( $validity_days * 86400 ) ) ) )->setTimezone( $utc )->format( 'Y-m-d\TH:i:s\Z' );

		$raw_payload = array(
			'sequence'   => $sequence,
			'issued_at'  => $issued_at,
			'expires_at' => $expires_at,
			'advisories' => $source['advisories'],
		);

		$normalized = AdvisoryVerifier::normalize_payload( $raw_payload );
		if ( ! $normalized['valid'] ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CLI-only closed diagnostic code; never rendered in HTML.
			throw new RuntimeException( 'Advisory payload failed schema validation: ' . $normalized['code'] );
		}

		$secret_key = self::decode_secret_key( $signing_key_b64, $keys[ $key_id ] );
		try {
			$canonical = AdvisoryVerifier::canonical_payload_bytes( $normalized['payload'] );
			$signature = sodium_crypto_sign_detached( $canonical, $secret_key );
		} finally {
			sodium_memzero( $secret_key );
		}

		$output_advisories = array();
		foreach ( $normalized['payload']['advisories'] as $advisory ) {
			$item = array(
				'id'       => $advisory['id'],
				'severity' => $advisory['severity'],
				'title'    => $advisory['title'],
				'summary'  => $advisory['summary'],
			);
			if ( null !== $advisory['action_label'] ) {
				$item['action_label'] = $advisory['action_label'];
			}
			if ( null !== $advisory['action_url'] ) {
				$item['action_url'] = $advisory['action_url'];
			}
			if ( array() !== $advisory['targets'] ) {
				$item['targets'] = $advisory['targets'];
			}
			$output_advisories[] = $item;
		}

		$document = array(
			'schema'         => AdvisoryVerifier::SCHEMA,
			'schema_version' => AdvisoryVerifier::SCHEMA_VERSION,
			'key_id'         => $key_id,
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Ed25519 detached signature JSON transport encoding.
			'signature'      => base64_encode( $signature ),
			'payload'        => array(
				'sequence'   => $normalized['payload']['sequence'],
				'issued_at'  => $normalized['payload']['issued_at'],
				'expires_at' => $normalized['payload']['expires_at'],
				'advisories' => $output_advisories,
			),
		);

		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Standalone CLI tool outside WordPress runtime.
		$encoded = json_encode( $document, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR ) . "\n";

		$verified = ( new AdvisoryVerifier( $keys ) )->verify( $encoded, $now_ts, $sequence );
		if ( ! $verified['valid'] ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CLI-only closed diagnostic code; never rendered in HTML.
			throw new RuntimeException( 'Signed advisory self-verification failed: ' . $verified['code'] );
		}

		return $encoded;
	}

	/**
	 * Decode a base64 Ed25519 secret key (64 bytes) or seed (32 bytes) and verify it matches the pinned public key.
	 *
	 * @return non-empty-string
	 * @throws RuntimeException When key material is malformed or does not match the pinned public key.
	 */
	private static function decode_secret_key( #[\SensitiveParameter] string $signing_key_b64, string $expected_public_key_b64 ): string {
		$trimmed = trim( $signing_key_b64 );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Ed25519 binary key transport decoding.
		$raw_key = base64_decode( $trimmed, true );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Ed25519 binary key transport decoding.
		$expected_public_key = base64_decode( $expected_public_key_b64, true );

		if ( ! is_string( $raw_key ) || ! is_string( $expected_public_key ) || SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES !== strlen( $expected_public_key ) ) {
			throw new RuntimeException( 'Advisory signing key material is invalid.' );
		}

		$secret_key = '';
		if ( SODIUM_CRYPTO_SIGN_SEEDBYTES === strlen( $raw_key ) ) {
			$keypair    = sodium_crypto_sign_seed_keypair( $raw_key );
			$secret_key = sodium_crypto_sign_secretkey( $keypair );
			sodium_memzero( $keypair );
		} elseif ( SODIUM_CRYPTO_SIGN_SECRETKEYBYTES === strlen( $raw_key ) ) {
			$secret_key = $raw_key;
		} else {
			sodium_memzero( $raw_key );
			throw new RuntimeException( 'Advisory signing key must be a base64-encoded 32-byte seed or 64-byte libsodium secret key.' );
		}
		sodium_memzero( $raw_key );

		$derived_public_key = sodium_crypto_sign_publickey_from_secretkey( $secret_key );
		if ( ! hash_equals( $expected_public_key, $derived_public_key ) ) {
			sodium_memzero( $secret_key );
			throw new RuntimeException( 'Signing key does not match the pinned public key for the selected key_id.' );
		}

		return $secret_key;
	}

	/**
	 * Execute the CLI command and return a process exit code.
	 *
	 * @param list<string> $argv
	 */
	public static function main( array $argv ): int {
		$mode          = null;
		$input         = null;
		$output        = null;
		$sequence      = null;
		$min_sequence  = 0;
		$key_id        = self::DEFAULT_KEY_ID;
		$validity_days = self::DEFAULT_VALIDITY_DAYS;
		$now_ts        = null;
		$public_key    = null;

		foreach ( array_slice( $argv, 1 ) as $arg ) {
			if ( '--sign' === $arg ) {
				$mode = 'sign';
			} elseif ( '--verify' === $arg ) {
				$mode = 'verify';
			} elseif ( str_starts_with( $arg, '--input=' ) ) {
				$input = substr( $arg, 8 );
			} elseif ( str_starts_with( $arg, '--output=' ) ) {
				$output = substr( $arg, 9 );
			} elseif ( str_starts_with( $arg, '--sequence=' ) ) {
				$sequence = self::parse_non_negative_int( substr( $arg, 11 ) );
			} elseif ( str_starts_with( $arg, '--min-sequence=' ) ) {
				$min_sequence = self::parse_non_negative_int( substr( $arg, 15 ) ) ?? -1;
			} elseif ( str_starts_with( $arg, '--key-id=' ) ) {
				$key_id = substr( $arg, 9 );
			} elseif ( str_starts_with( $arg, '--validity-days=' ) ) {
				$validity_days = self::parse_non_negative_int( substr( $arg, 16 ) ) ?? -1;
			} elseif ( str_starts_with( $arg, '--now=' ) || str_starts_with( $arg, '--issued-at=' ) ) {
				$raw_time = str_starts_with( $arg, '--now=' ) ? substr( $arg, 6 ) : substr( $arg, 12 );
				$parsed   = DateTimeImmutable::createFromFormat( '!Y-m-d\TH:i:s\Z', $raw_time, new DateTimeZone( 'UTC' ) );
				if ( false === $parsed || $parsed->format( 'Y-m-d\TH:i:s\Z' ) !== $raw_time ) {
					self::write_stderr( 'Invalid UTC timestamp; expected YYYY-MM-DDTHH:MM:SSZ.' );
					return 2;
				}
				$now_ts = $parsed->getTimestamp();
			} elseif ( str_starts_with( $arg, '--public-key=' ) ) {
				$public_key = substr( $arg, 13 );
			} else {
				self::write_stderr( 'Unknown argument: ' . $arg );
				return 2;
			}
		}

		$public_keys = null !== $public_key ? array( $key_id => $public_key ) : null;

		if ( 'sign' === $mode ) {
			if ( null === $input || '' === $input || null === $output || '' === $output || null === $sequence || $sequence < 1 ) {
				self::write_stderr( 'Usage: php scripts/sign-advisories.php --sign --input=<source.json> --output=<advisories.json> --sequence=<int> [--key-id=<id>] [--validity-days=75]' );
				return 2;
			}
			$signing_key = getenv( self::ENV_SIGNING_KEY );
			if ( ! is_string( $signing_key ) || '' === trim( $signing_key ) ) {
				self::write_stderr( 'Missing environment variable ' . self::ENV_SIGNING_KEY . '.' );
				return 1;
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- CLI reads local advisory source manifest.
			$source_json = is_file( $input ) && is_readable( $input ) ? file_get_contents( $input ) : false;
			if ( ! is_string( $source_json ) ) {
				self::write_stderr( 'Unable to read input file.' );
				return 1;
			}
			try {
				$signed = self::sign_source_json( $source_json, $signing_key, $sequence, $key_id, $validity_days, $now_ts, $public_keys );
			} catch ( RuntimeException $error ) {
				self::write_stderr( $error->getMessage() );
				return 1;
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- CLI writes signed advisories output artifact.
			if ( false === file_put_contents( $output, $signed ) ) {
				self::write_stderr( 'Unable to write output file.' );
				return 1;
			}
			return 0;
		}

		if ( 'verify' === $mode ) {
			if ( null === $input || '' === $input || $min_sequence < 0 ) {
				self::write_stderr( 'Usage: php scripts/sign-advisories.php --verify --input=<advisories.json> [--min-sequence=<int>] [--now=<UTC-ISO8601>]' );
				return 2;
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- CLI reads signed advisory document for verification.
			$raw_json = is_file( $input ) && is_readable( $input ) ? file_get_contents( $input ) : false;
			if ( ! is_string( $raw_json ) ) {
				self::write_stderr( 'Unable to read input file.' );
				return 1;
			}
			$result = ( new AdvisoryVerifier( $public_keys ) )->verify( $raw_json, $now_ts ?? time(), $min_sequence );
			if ( ! $result['valid'] ) {
				self::write_stderr( 'Advisory verification failed: ' . $result['code'] );
				return 1;
			}
			return 0;
		}

		self::write_stderr( 'Specify --sign or --verify.' );
		return 2;
	}

	private static function parse_non_negative_int( string $value ): ?int {
		if ( 1 !== preg_match( '/\A(?:0|[1-9][0-9]*)\z/D', $value ) ) {
			return null;
		}
		$parsed = filter_var( $value, FILTER_VALIDATE_INT );

		return is_int( $parsed ) ? $parsed : null;
	}

	private static function write_stderr( string $message ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Standalone CLI diagnostic output on STDERR.
		fwrite( STDERR, $message . "\n" );
	}
}

if ( PHP_SAPI === 'cli' && isset( $_SERVER['SCRIPT_FILENAME'] ) && is_string( $_SERVER['SCRIPT_FILENAME'] ) && realpath( $_SERVER['SCRIPT_FILENAME'] ) === __FILE__ ) {
	/** @var list<string> $ran_booster_sign_argv */
	$ran_booster_sign_argv = is_array( $_SERVER['argv'] ?? null ) ? array_values( array_filter( $_SERVER['argv'], 'is_string' ) ) : array();
	exit( (int) AdvisorySigner::main( $ran_booster_sign_argv ) );
}
