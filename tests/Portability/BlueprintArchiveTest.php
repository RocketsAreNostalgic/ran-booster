<?php
/**
 * Unit tests for BlueprintArchive plain and libsodium-sealed ZIP transport.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Portability;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RAN\Portability\BlueprintArchive;
use RAN\Portability\BlueprintCredential;
use RAN\Portability\BlueprintPackage;
use RAN\Portability\PackageBlueprint;
use RAN\Tests\Support\AssertsExceptions;
use RAN\Tests\Support\AssertsNoPhpWarnings;
use RAN\Tests\Support\CapturesBoosterLog;
use ZipArchive;

#[CoversClass( BlueprintArchive::class )]
final class BlueprintArchiveTest extends TestCase {
	use AssertsExceptions;
	use AssertsNoPhpWarnings;
	use CapturesBoosterLog;

	private const PASSWORD = 'correct-horse-battery-staple';

	private BlueprintArchive $archive;
	private string $file;

	#[Before]
	protected function set_up(): void {
		$this->archive = new BlueprintArchive();
		$this->file    = sys_get_temp_dir() . '/ran-booster-' . bin2hex( random_bytes( 8 ) ) . '.zip';
	}

	#[After]
	protected function tear_down(): void {
		$this->stop_log_capture();
		$file = $this->file ?? '';
		if ( '' !== $file && ( is_link( $file ) || is_file( $file ) ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test-only temporary archive cleanup.
			unlink( $file );
		}
	}

	public function test_package_only_archive_has_one_plain_entry_and_round_trips(): void {
		$blueprint = $this->package_blueprint();

		$this->archive->write_to( $this->file, $blueprint, null );

		$zip = $this->open();
		// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- ZipArchive exposes the native numFiles property.
		self::assertSame( 1, $zip->numFiles );
		self::assertSame( BlueprintArchive::ENTRY, $zip->getNameIndex( 0 ) );
		$entry = $zip->statIndex( 0 );
		self::assertIsArray( $entry );
		self::assertSame( ZipArchive::EM_NONE, $entry['encryption_method'] );
		$zip->close();
		self::assertSame( $blueprint->canonical_json(), $this->archive->read_from( $this->file, '' )->canonical_json() );
	}

	public function test_credential_archive_is_sealed_with_authenticated_interactive_parameters_and_round_trips(): void {
		$blueprint = $this->credential_blueprint();

		$this->archive->write_to( $this->file, $blueprint, self::PASSWORD );
		$zip   = $this->open();
		$entry = $zip->statIndex( 0 );
		self::assertIsArray( $entry );
		self::assertSame( array( BlueprintArchive::SEALED_ENTRY, ZipArchive::EM_NONE ), array( $entry['name'], $entry['encryption_method'] ) );
		$envelope = $zip->getFromIndex( 0 );
		$zip->close();
		self::assertIsString( $envelope );
		// Neither the secret nor the package is readable without the password.
		foreach ( array( 'token-canary-value', 'example/example.php' ) as $hidden ) {
			self::assertStringNotContainsString( $hidden, $envelope );
		}
		$header = json_decode( $envelope, true );
		self::assertIsArray( $header );
		self::assertSame( array( 'format', 'version', 'kdf', 'opslimit', 'memlimit', 'salt', 'nonce', 'ciphertext' ), array_keys( $header ) );
		self::assertSame(
			array( BlueprintArchive::SEAL_FORMAT, BlueprintArchive::SEAL_VERSION, 'argon2id13', SODIUM_CRYPTO_PWHASH_OPSLIMIT_INTERACTIVE, SODIUM_CRYPTO_PWHASH_MEMLIMIT_INTERACTIVE ),
			array( $header['format'], $header['version'], $header['kdf'], $header['opslimit'], $header['memlimit'] )
		);
		self::assertSame( $blueprint->canonical_json(), $this->archive->read_from( $this->file, self::PASSWORD )->canonical_json() );
	}

	public function test_password_floor_counts_characters_and_variety_and_accepts_the_generator_encoding(): void {
		self::assertTrue( BlueprintArchive::accepts_password( self::PASSWORD ) );
		self::assertTrue( BlueprintArchive::accepts_password( str_repeat( 'é', 10 ) . 'abcdefghij' ) );
		foreach ( array( null, str_repeat( '😀', 5 ), str_repeat( 'a', 25 ), 'abababababababababababab', 'abcdefgh' . str_repeat( 'z', 20 ), str_repeat( 'abcdefghij', 25 ) . 'abcdefg', "valid-length-password\n", "valid-length-pass\x7fword" ) as $password ) {
			self::assertFalse( BlueprintArchive::accepts_password( $password ), (string) $password );
		}
		// Four-byte characters reach exactly 1,024 bytes at 256 characters; anything longer is refused before it is split.
		$wide = str_repeat( '😀😁😂😃😄😅😆😇😈😉', 25 ) . '😀😁😂😃😄😅';
		self::assertTrue( BlueprintArchive::accepts_password( $wide ) );
		self::assertFalse( BlueprintArchive::accepts_password( $wide . 'a' ) );
		self::assertFalse( BlueprintArchive::accepts_password( str_repeat( 'abcdefghij', 1048576 ) ) );
		// Reproduces the Portability screen generator's encoding (base64url of 24 random bytes) in PHP; the floor must never refuse it.
		for ( $sample = 0; $sample < 100000; ++$sample ) {
			$generated = rtrim( strtr( base64_encode( random_bytes( 24 ) ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Reproduces the browser generator's encoding.
			if ( ! BlueprintArchive::accepts_password( $generated ) ) {
				self::fail( 'Generated password refused: ' . $generated );
			}
		}
	}

	public function test_write_rejects_password_and_credential_mismatch(): void {
		foreach ( array(
			array( $this->package_blueprint(), 'unneeded-password-value' ),
			array( $this->credential_blueprint(), null ),
			array( $this->credential_blueprint(), '' ),
			array( $this->credential_blueprint(), 'too-short' ),
			array( $this->credential_blueprint(), "valid-length-password\n" ),
			array( $this->credential_blueprint(), str_repeat( 'ab', 15 ) ),
		) as [ $blueprint, $password ] ) {
			$this->assert_write_fails( $blueprint, $password );
		}
		self::assertFalse( is_file( $this->file ) );
	}

	public function test_seal_refusals_are_logged_by_code_only(): void {
		$this->start_log_capture();
		foreach ( array( null, str_repeat( 'ab', 15 ) ) as $password ) {
			$this->assert_write_fails( $this->credential_blueprint(), $password );
			self::assertFalse( is_file( $this->file ) );
		}
		self::assertSame( array_fill( 0, 2, $this->refusal( 'seal_refused' ) ), $this->captured_log_lines() );
	}

	public function test_credential_bearing_blueprint_is_redacted_from_write_trace(): void {
		$exception = self::assert_throws(
			InvalidArgumentException::class,
			fn() => $this->archive->write_to( $this->file, $this->credential_blueprint(), null ),
			'Expected archive write failure.'
		);
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Test-only inspection of redacted exception arguments.
		self::assertStringNotContainsString( 'token-canary-value', var_export( $exception->getTrace(), true ) );
	}

	public function test_read_rejects_missing_and_wrong_passwords_without_leaking_details(): void {
		$this->archive->write_to( $this->file, $this->credential_blueprint(), self::PASSWORD );
		$this->start_log_capture();

		foreach ( array( null, '', 'wrong-password-value-long-enough' ) as $password ) {
			$exception = $this->assert_read_invalid( $password );
			self::assertStringNotContainsString( 'password', strtolower( $exception->getMessage() ) );
		}
		// Only the wrong password reaches the cipher; a missing one is refused before.
		self::assertSame( array( $this->refusal( 'unseal_failed' ) ), $this->captured_log_lines() );
	}

	public function test_sealed_header_and_ciphertext_are_authenticated(): void {
		$json = $this->credential_blueprint()->canonical_json();
		$this->start_log_capture();
		// The non-canonical variants decode to the genuine header, so only the exact-bytes check refuses them.
		$tampered = array( 'salt', 'nonce', 'ciphertext', 'short salt', 'short nonce', 'short ciphertext', 'whitespace', 'escape', 'duplicate' );
		foreach ( $tampered as $field ) {
			$this->write_sealed( $json, tamper: $field );
			$this->assert_read_invalid( self::PASSWORD );
		}
		$this->write_sealed( $json );
		self::assertCount( 1, $this->archive->read_from( $this->file, self::PASSWORD )->credentials );
		self::assertSame( array_fill( 0, count( $tampered ), $this->refusal( 'unseal_failed' ) ), $this->captured_log_lines() );
	}

	public function test_header_parameters_outside_the_allowed_set_are_refused_before_key_derivation(): void {
		$json = $this->credential_blueprint()->canonical_json();
		$this->start_log_capture();
		// A genuinely sealed archive with stronger parameters would open if the header chose them, so this proves the guard.
		$this->write_sealed( $json, SODIUM_CRYPTO_PWHASH_OPSLIMIT_INTERACTIVE + 1 );
		$this->assert_read_invalid( self::PASSWORD );
		// A crafted header asking for a terabyte of memory is refused with the same code instead of attempting it.
		$this->write_sealed( $json, memlimit: 1 << 40, derive: false );
		$this->assert_read_invalid( self::PASSWORD );
		$this->write_sealed( $json, opslimit: '2' );
		$this->assert_read_invalid( self::PASSWORD );

		self::assertSame( array_fill( 0, 3, $this->refusal( 'seal_parameters_rejected' ) ), $this->captured_log_lines() );
	}

	public function test_credentials_need_a_sealed_entry_and_a_sealed_entry_needs_credentials(): void {
		$this->start_log_capture();
		$this->write_raw( $this->credential_blueprint()->canonical_json() );
		$this->assert_read_invalid();
		$this->assert_read_invalid( self::PASSWORD );

		$this->write_sealed( $this->package_blueprint()->canonical_json() );
		$this->assert_read_invalid( self::PASSWORD );
		$this->assert_read_invalid();

		self::assertSame( array( $this->refusal( 'credentials_unsealed' ), $this->refusal( 'document_invalid' ) ), $this->captured_log_lines() );
	}

	public function test_zip_encrypted_credential_archives_need_a_new_export(): void {
		$this->require_aes();
		$this->write_raw( $this->credential_blueprint()->canonical_json(), ZipArchive::EM_AES_256, self::PASSWORD );
		$this->start_log_capture();
		foreach ( array( self::PASSWORD, null ) as $password ) {
			$code = null;
			$this->assert_read_invalid( $password, $code );
			self::assertSame( 'legacy_format', $code );
		}
		self::assertSame( array_fill( 0, 2, $this->refusal( 'legacy_format' ) ), $this->captured_log_lines() );

		$this->write_raw( '{}' );
		$this->assert_read_invalid( null, $code );
		self::assertNull( $code );

		// An AES-256 ZIP carrying blueprint.sealed.json is malformed, not a historical V1 credential archive.
		$this->write_raw( '{}', ZipArchive::EM_AES_256, self::PASSWORD, BlueprintArchive::SEALED_ENTRY );
		$this->assert_read_invalid( self::PASSWORD, $code );
		self::assertNull( $code );
	}

	public function test_rejects_unsupported_layouts_encryption_and_content(): void {
		foreach ( array( 'other.json', BlueprintArchive::ENTRY, BlueprintArchive::ENTRY . '/' ) as $entry_name ) {
			$this->write_raw( '{}', name: $entry_name );
			$this->assert_read_invalid();
		}

		$this->write_raw( ( new PackageBlueprint( array() ) )->canonical_json(), ZipArchive::EM_TRAD_PKWARE, self::PASSWORD );
		$this->assert_read_invalid( self::PASSWORD );

		$zip = new ZipArchive();
		self::assertTrue( $zip->open( $this->file, ZipArchive::CREATE | ZipArchive::OVERWRITE ) );
		self::assertTrue( $zip->addFromString( BlueprintArchive::ENTRY, ( new PackageBlueprint( array() ) )->canonical_json() ) );
		self::assertTrue( $zip->addFromString( 'extra.json', '{}' ) );
		self::assertTrue( $zip->close() );
		$this->assert_read_invalid();
	}

	public function test_unknown_blueprint_version_fails_without_rewriting_the_archive(): void {
		$json = str_replace(
			'"version":' . PackageBlueprint::VERSION,
			'"version":' . ( PackageBlueprint::VERSION + 1 ),
			$this->package_blueprint()->canonical_json()
		);
		$this->write_raw( $json );
		$before = $this->read_archive_bytes();

		$this->assert_read_invalid();

		self::assertSame( $before, $this->read_archive_bytes() );
	}

	public function test_original_v1_archives_normalize_only_without_credentials(): void {
		$legacy = '{"format":"ran-booster-package-blueprint","version":1,"packages":[{"type":"plugin","identifier":"example/example.php","display_name":"Example","provider":"gh","provider_repository_id":"123","repository":"owner/repository","branch":"main","subdirectory":null}],"credentials":[]}';
		$this->write_raw( $legacy );
		self::assertSame( 'main', $this->archive->read_from( $this->file, null )->packages[0]->branch );
		// Credentials travel only in sealed V2 archives, so a V1 credential document is refused even when sealed.
		$credential  = '{"provider":"gh","label":"Token","kind":"classic","configuration":{},"secret":"legacy-canary","packages":[{"type":"plugin","identifier":"example/example.php"}]}';
		$with_secret = str_replace( '"credentials":[]', '"credentials":[' . $credential . ']', $legacy );
		$this->write_sealed( $with_secret );
		$this->assert_read_invalid( self::PASSWORD );
		$this->write_raw( $with_secret );
		$this->assert_read_invalid();
		$this->write_raw( str_replace( '"branch":"main"', '"branch":null', $legacy ) );
		$this->assert_read_invalid();
	}

	public function test_rejects_oversized_and_tampered_archives(): void {
		$this->write_raw( str_repeat( 'x', BlueprintArchive::MAX_BYTES + 1 ) );
		$this->assert_read_invalid();

		$this->archive->write_to( $this->file, $this->package_blueprint(), null );
		$bytes     = $this->read_archive_bytes();
		$bytes[30] = chr( ord( $bytes[30] ) ^ 1 );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test-only archive corruption.
		self::assertNotFalse( file_put_contents( $this->file, $bytes ) );
		$this->assert_read_invalid();
	}

	public function test_write_normalizes_libzip_warnings(): void {
		self::assert_no_php_warnings(
			fn(): InvalidArgumentException => $this->assert_write_fails( new PackageBlueprint( array() ), null, sys_get_temp_dir() )
		);
	}

	private function write_raw( string $json, int $encryption = ZipArchive::EM_NONE, ?string $password = null, string $name = BlueprintArchive::ENTRY ): void {
		$zip = new ZipArchive();
		self::assertTrue( $zip->open( $this->file, ZipArchive::CREATE | ZipArchive::OVERWRITE ) );
		self::assertTrue( $zip->addFromString( $name, $json ) );
		if ( ZipArchive::EM_NONE !== $encryption ) {
			self::assertTrue( $zip->setPassword( (string) $password ) );
			self::assertTrue( $zip->setEncryptionName( $name, $encryption ) );
		}
		self::assertTrue( $zip->close() );
	}

	/** Seals $json the way the archive does, optionally with other parameters or one tampered field. */
	private function write_sealed( string $json, int|string $opslimit = SODIUM_CRYPTO_PWHASH_OPSLIMIT_INTERACTIVE, int $memlimit = SODIUM_CRYPTO_PWHASH_MEMLIMIT_INTERACTIVE, ?string $tamper = null, bool $derive = true ): void {
		$salt       = random_bytes( SODIUM_CRYPTO_PWHASH_SALTBYTES );
		$nonce      = random_bytes( SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES );
		$header     = array(
			'format'   => BlueprintArchive::SEAL_FORMAT,
			'version'  => BlueprintArchive::SEAL_VERSION,
			'kdf'      => 'argon2id13',
			'opslimit' => $opslimit,
			'memlimit' => $memlimit,
			'salt'     => sodium_bin2base64( $salt, SODIUM_BASE64_VARIANT_ORIGINAL ),
			'nonce'    => sodium_bin2base64( $nonce, SODIUM_BASE64_VARIANT_ORIGINAL ),
		);
		$key        = $derive ? sodium_crypto_pwhash( SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES, self::PASSWORD, $salt, (int) $opslimit, $memlimit, SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13 ) : random_bytes( SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES );
		$ciphertext = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt( $json, (string) wp_json_encode( $header, JSON_UNESCAPED_SLASHES ), $nonce, $key );
		$header    += array( 'ciphertext' => sodium_bin2base64( $ciphertext, SODIUM_BASE64_VARIANT_ORIGINAL ) );
		if ( in_array( $tamper, array( 'salt', 'nonce', 'ciphertext', 'short salt', 'short nonce', 'short ciphertext' ), true ) ) {
			$field   = str_replace( 'short ', '', $tamper );
			$encoded = $header[ $field ];
			self::assertIsString( $encoded );
			$bytes = sodium_base642bin( $encoded, SODIUM_BASE64_VARIANT_ORIGINAL );
			$bytes = match ( $tamper ) {
				$field => chr( ord( $bytes[0] ) ^ 1 ) . substr( $bytes, 1 ),
				'short ciphertext' => substr( $bytes, 0, SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_ABYTES - 1 ),
				default => substr( $bytes, 1 ),
			};
			$header[ $field ] = sodium_bin2base64( $bytes, SODIUM_BASE64_VARIANT_ORIGINAL );
		}
		$envelope = (string) wp_json_encode( $header, JSON_UNESCAPED_SLASHES );
		$envelope = match ( $tamper ) {
			'whitespace' => str_replace( ',"', ', "', $envelope ),
			'escape' => str_replace( '"argon2id13"', '"\\u0061rgon2id13"', $envelope ),
			'duplicate' => '{"format":"other",' . substr( $envelope, 1 ),
			default => $envelope,
		};
		$this->write_raw( $envelope, name: BlueprintArchive::SEALED_ENTRY );
	}

	private function read_archive_bytes(): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Test-only raw archive byte inspection.
		$bytes = file_get_contents( $this->file );
		self::assertIsString( $bytes );

		return $bytes;
	}

	private function refusal( string $code ): string {
		return '[ran-booster] Blueprint archive refused. {"operation":"portability_archive","outcome_code":"' . $code . '"}';
	}

	private function open(): ZipArchive {
		$zip = new ZipArchive();
		self::assertTrue( $zip->open( $this->file ) );

		return $zip;
	}

	private function assert_read_invalid( ?string $password = null, ?string &$code = null ): InvalidArgumentException {
		return self::assert_throws(
			InvalidArgumentException::class,
			function () use ( $password, &$code ): void {
				$this->archive->read_from( $this->file, $password, $code );
			},
			'Expected archive rejection.',
			'The portability archive is invalid.'
		);
	}

	private function assert_write_fails( PackageBlueprint $blueprint, ?string $password, ?string $path = null ): InvalidArgumentException {
		return self::assert_throws(
			InvalidArgumentException::class,
			fn() => $this->archive->write_to( $path ?? $this->file, $blueprint, $password ),
			'Expected archive write failure.',
			'The portability archive could not be written.'
		);
	}

	private function require_aes(): void {
		if ( ! ZipArchive::isEncryptionMethodSupported( ZipArchive::EM_AES_256, true ) || ! ZipArchive::isEncryptionMethodSupported( ZipArchive::EM_AES_256, false ) ) {
			self::markTestSkipped( 'The current PHP/libzip runtime does not support ZIP AES-256.' );
		}
	}

	private function package_blueprint(): PackageBlueprint {
		return new PackageBlueprint( array( $this->package() ) );
	}

	private function credential_blueprint(): PackageBlueprint {
		$identity = array(
			'type'       => 'plugin',
			'identifier' => 'example/example.php',
		);

		return new PackageBlueprint(
			array( $this->package() ),
			array( new BlueprintCredential( 'gh', 'Team token', 'classic', array( 'owner' => '' ), 'token-canary-value', array( $identity ) ) )
		);
	}

	private function package(): BlueprintPackage {
		return new BlueprintPackage( 'plugin', 'example/example.php', 'Example Plugin', 'gh', '123', 'owner/repository', 'main', null );
	}
}
