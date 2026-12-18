<?php
/**
 * Unit tests for AdvisorySeverity, AdvisoryVerifier, and scripts/sign-advisories.php.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Advisories;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\Advisories\AdvisoryService;
use RAN\Advisories\AdvisorySeverity;
use RAN\Advisories\AdvisoryVerifier;
use RAN\Tooling\AdvisorySigner;

require_once dirname( __DIR__, 2 ) . '/scripts/sign-advisories.php';

/** Verifies closed severity taxonomy, pinned Ed25519 keys, anti-rollback, URL pinning, and CLI signing. */
final class AdvisoryVerifierTest extends TestCase {

	private const int BASE_NOW = 1797638400; // 2026-12-19T00:00:00Z.

	public function test_severity_enum_is_strictly_closed_without_marketing_or_promotion_constants(): void {
		$values = array_map(
			static fn ( AdvisorySeverity $severity_case ): string => $severity_case->value,
			AdvisorySeverity::cases()
		);

		self::assertSame( array( 'critical', 'warning', 'notice' ), $values );
		self::assertNull( AdvisorySeverity::tryFrom( 'marketing' ) );
		self::assertNull( AdvisorySeverity::tryFrom( 'promotion' ) );
		self::assertSame( 'error', AdvisorySeverity::Critical->notice_intent() );
		self::assertSame( 'warning', AdvisorySeverity::Warning->notice_intent() );
		self::assertSame( 'info', AdvisorySeverity::Notice->notice_intent() );
		self::assertTrue( AdvisorySeverity::Critical->show_booster_wide() );
		self::assertTrue( AdvisorySeverity::Warning->show_booster_wide() );
		self::assertFalse( AdvisorySeverity::Notice->show_booster_wide() );

		foreach ( array( AdvisorySeverity::class, AdvisoryVerifier::class, AdvisoryService::class ) as $class_name ) {
			$reflection = new \ReflectionClass( $class_name );
			foreach ( array_keys( $reflection->getConstants() ) as $constant_name ) {
				self::assertDoesNotMatchRegularExpression( '/MARKET|PROMO|HIDE_PROMO/i', (string) $constant_name );
			}
		}
	}

	public function test_pinned_public_keys_match_maintainer_fingerprints(): void {
		$expected = array(
			'advisory-primary-2026' => array(
				'base64' => 'fIxaHcUmeiWUEb/rF0UnOwB/betZ4adrDmS33IDWWkE=',
				'sha256' => '54471abbec50825361e5f0753eab6844443d15d9210a126480e5f07bcf69f879',
			),
			'advisory-backup-2026'  => array(
				'base64' => 'xQXH4lT5BRmNuWaXfeorrGIShqVhNelgA7IYFPouu7g=',
				'sha256' => '3cd54cb397a7de854e7a9768d638e4e1d032a070b219f39843704f65b0b00515',
			),
		);

		self::assertSame( array_keys( $expected ), array_keys( AdvisoryVerifier::PINNED_PUBLIC_KEYS ) );
		foreach ( $expected as $key_id => $spec ) {
			self::assertSame( $spec['base64'], AdvisoryVerifier::PINNED_PUBLIC_KEYS[ $key_id ] );
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Verify exact 32-byte Ed25519 key length and SHA-256 fingerprint.
			$raw = base64_decode( AdvisoryVerifier::PINNED_PUBLIC_KEYS[ $key_id ], true );
			self::assertIsString( $raw );
			self::assertSame( SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES, strlen( $raw ) );
			self::assertSame( $spec['sha256'], hash( 'sha256', $raw ) );
		}
	}

	public function test_two_key_verifier_accepts_both_primary_and_backup_keys_and_rejects_tampering(): void {
		$primary  = sodium_crypto_sign_keypair();
		$backup   = sodium_crypto_sign_keypair();
		$rogue    = sodium_crypto_sign_keypair();
		$keys     = array(
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Ephemeral test Ed25519 public keys.
			'advisory-primary-2026' => base64_encode( sodium_crypto_sign_publickey( $primary ) ),
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Ephemeral test Ed25519 public keys.
			'advisory-backup-2026'  => base64_encode( sodium_crypto_sign_publickey( $backup ) ),
		);
		$verifier = new AdvisoryVerifier( $keys );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Pure PHP unit test outside WordPress bootstrap.
		$source = json_encode(
			array(
				'schema'         => AdvisorySigner::SOURCE_SCHEMA,
				'schema_version' => AdvisorySigner::SOURCE_SCHEMA_VERSION,
				'advisories'     => array(
					array(
						'id'           => 'RAN-2026-0001',
						'severity'     => 'critical',
						'title'        => 'Urgent security update required',
						'summary'      => 'Upgrade to 1.0.0-beta.60 immediately.',
						'action_label' => 'View GHSA advisory',
						'action_url'   => 'https://github.com/RocketsAreNostalgic/ran-booster/security/advisories/GHSA-1234-5678-9abc',
						'targets'      => array(
							'booster' => '<1.0.0-beta.60',
							'php'     => '>=8.3',
							'wp'      => '>=7.0',
						),
					),
				),
			),
			JSON_THROW_ON_ERROR
		);

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Ephemeral test Ed25519 secret key.
		$primary_doc = AdvisorySigner::sign_source_json( $source, base64_encode( sodium_crypto_sign_secretkey( $primary ) ), 5, 'advisory-primary-2026', 75, self::BASE_NOW, $keys );
		$verified_1  = $verifier->verify( $primary_doc, self::BASE_NOW + 60, 5 );
		self::assertTrue( $verified_1['valid'] );
		self::assertSame( 'advisory-primary-2026', $verified_1['key_id'] );
		self::assertSame( 5, $verified_1['payload']['sequence'] );

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Ephemeral test Ed25519 backup key.
		$backup_doc = AdvisorySigner::sign_source_json( $source, base64_encode( sodium_crypto_sign_secretkey( $backup ) ), 6, 'advisory-backup-2026', 60, self::BASE_NOW, $keys );
		$verified_2 = $verifier->verify( $backup_doc, self::BASE_NOW + 60, 5 );
		self::assertTrue( $verified_2['valid'] );
		self::assertSame( 'advisory-backup-2026', $verified_2['key_id'] );
		self::assertSame( 6, $verified_2['payload']['sequence'] );

		// Tampered title invalidates the signature.
		$tampered = str_replace( 'Urgent security update required', 'Tampered security title', $primary_doc );
		self::assertSame(
			array(
				'valid' => false,
				'code'  => 'signature_invalid',
			),
			$verifier->verify( $tampered, self::BASE_NOW + 60, 0 )
		);

		// Signature produced by an unpinned rogue key fails verification.
		$rogue_decoded      = json_decode( $primary_doc, true, 16, JSON_THROW_ON_ERROR );
		$normalized_payload = AdvisoryVerifier::normalize_payload( $rogue_decoded['payload'] );
		self::assertTrue( $normalized_payload['valid'] );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Ephemeral test Ed25519 rogue signature.
		$rogue_decoded['signature'] = base64_encode( sodium_crypto_sign_detached( AdvisoryVerifier::canonical_payload_bytes( $normalized_payload['payload'] ), sodium_crypto_sign_secretkey( $rogue ) ) );
		self::assertSame(
			array(
				'valid' => false,
				'code'  => 'signature_invalid',
			),
			// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Pure PHP unit test outside WordPress bootstrap.
			$verifier->verify( json_encode( $rogue_decoded, JSON_THROW_ON_ERROR ), self::BASE_NOW + 60, 0 )
		);
	}

	public function test_verifier_enforces_expiry_validity_window_and_monotonic_sequence_anti_rollback(): void {
		$pair     = sodium_crypto_sign_keypair();
		$keys     = array(
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Ephemeral test Ed25519 public key.
			'advisory-primary-2026' => base64_encode( sodium_crypto_sign_publickey( $pair ) ),
		);
		$verifier = new AdvisoryVerifier( $keys );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Pure PHP unit test outside WordPress bootstrap.
		$empty = json_encode(
			array(
				'schema'         => AdvisorySigner::SOURCE_SCHEMA,
				'schema_version' => AdvisorySigner::SOURCE_SCHEMA_VERSION,
				'advisories'     => array(),
			),
			JSON_THROW_ON_ERROR
		);

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Ephemeral test Ed25519 secret key.
		$doc = AdvisorySigner::sign_source_json( $empty, base64_encode( sodium_crypto_sign_secretkey( $pair ) ), 10, 'advisory-primary-2026', 60, self::BASE_NOW, $keys );

		// Valid at exact expires_at boundary, expired 1 second later.
		self::assertTrue( $verifier->verify( $doc, self::BASE_NOW + ( 60 * 86400 ), 10 )['valid'] );
		self::assertSame(
			array(
				'valid' => false,
				'code'  => 'expired',
			),
			$verifier->verify( $doc, self::BASE_NOW + ( 60 * 86400 ) + 1, 10 )
		);

		// Future issued_at beyond skew tolerance is rejected.
		self::assertSame(
			array(
				'valid' => false,
				'code'  => 'not_yet_valid',
			),
			$verifier->verify( $doc, self::BASE_NOW - 301, 0 )
		);

		// Monotonic anti-rollback rejects any sequence lower than stored floor.
		self::assertSame(
			array(
				'valid' => false,
				'code'  => 'sequence_rollback',
			),
			$verifier->verify( $doc, self::BASE_NOW + 10, 11 )
		);

		// Window outside 60-90 days fails normalization/verification.
		foreach ( array( 59, 91 ) as $bad_days ) {
			$bad_payload = array(
				'sequence'   => 1,
				'issued_at'  => '2026-12-19T00:00:00Z',
				'expires_at' => gmdate( 'Y-m-d\TH:i:s\Z', self::BASE_NOW + ( $bad_days * 86400 ) ),
				'advisories' => array(),
			);
			self::assertSame(
				array(
					'valid' => false,
					'code'  => 'invalid_validity_window',
				),
				AdvisoryVerifier::normalize_payload( $bad_payload )
			);
		}
	}

	public function test_verifier_rejects_marketing_severity_and_unknown_fields(): void {
		$base = array(
			'sequence'   => 1,
			'issued_at'  => '2026-12-19T00:00:00Z',
			'expires_at' => '2027-03-04T00:00:00Z',
			'advisories' => array(
				array(
					'id'       => 'RAN-2026-MKT',
					'severity' => 'marketing',
					'title'    => 'Buy now',
					'summary'  => 'Not allowed in Core.',
				),
			),
		);
		self::assertSame(
			array(
				'valid' => false,
				'code'  => 'invalid_severity',
			),
			AdvisoryVerifier::normalize_payload( $base )
		);

		$base['advisories'][0]['severity'] = 'notice';
		$base['advisories'][0]['extra']    = 'disallowed';
		self::assertSame(
			array(
				'valid' => false,
				'code'  => 'invalid_advisory',
			),
			AdvisoryVerifier::normalize_payload( $base )
		);
	}

	/** @return array<string, array{0: string, 1: bool}> */
	public static function action_url_provider(): array {
		return array(
			'valid GHSA advisory'        => array( 'https://github.com/RocketsAreNostalgic/ran-booster/security/advisories/GHSA-1234-5678-abcd', true ),
			'valid release tag'          => array( 'https://github.com/RocketsAreNostalgic/ran-booster/releases/tag/v1.0.0-beta.60', true ),
			'valid org repo root'        => array( 'https://github.com/RocketsAreNostalgic/ran-booster', true ),
			'http downgrade rejected'    => array( 'http://github.com/RocketsAreNostalgic/ran-booster', false ),
			'other host rejected'        => array( 'https://evil.example/RocketsAreNostalgic/ran-booster', false ),
			'lookalike host rejected'    => array( 'https://github.com.evil.example/RocketsAreNostalgic/ran-booster', false ),
			'userinfo rejected'          => array( 'https://user@github.com/RocketsAreNostalgic/ran-booster', false ),
			'userpass rejected'          => array( 'https://user:pass@github.com/RocketsAreNostalgic/ran-booster', false ),
			'explicit port rejected'     => array( 'https://github.com:443/RocketsAreNostalgic/ran-booster', false ),
			'other org rejected'         => array( 'https://github.com/OtherOrg/ran-booster', false ),
			'wrong org case rejected'    => array( 'https://github.com/rocketsarenostalgic/ran-booster', false ),
			'empty org path rejected'    => array( 'https://github.com/RocketsAreNostalgic/', false ),
			'dotdot traversal rejected'  => array( 'https://github.com/RocketsAreNostalgic/ran-booster/../../evil/repo', false ),
			'encoded dotdot rejected'    => array( 'https://github.com/RocketsAreNostalgic/%2e%2e/evil/repo', false ),
			'dot segment rejected'       => array( 'https://github.com/RocketsAreNostalgic/./ran-booster', false ),
			'double slash rejected'      => array( 'https://github.com/RocketsAreNostalgic//ran-booster', false ),
			'query string rejected'      => array( 'https://github.com/RocketsAreNostalgic/ran-booster?next=https://evil.example', false ),
			'fragment rejected'          => array( 'https://github.com/RocketsAreNostalgic/ran-booster#readme', false ),
			'backslash rejected'         => array( 'https://github.com/RocketsAreNostalgic/ran-booster\\evil', false ),
			'javascript scheme rejected' => array( 'javascript:alert(1)', false ),
		);
	}

	#[DataProvider( 'action_url_provider' )]
	public function test_action_url_pinning_accepts_only_canonical_rockets_are_nostalgic_github_urls( string $url, bool $expected ): void {
		self::assertSame( $expected, AdvisoryVerifier::is_valid_action_url( $url ), $url );
	}

	public function test_local_target_filtering_and_surface_placement_order_by_severity(): void {
		$advisories = array(
			array(
				'id'           => 'notice-1',
				'severity'     => 'notice',
				'title'        => 'Compatibility note',
				'summary'      => 'Informational note for PHP 8.3+.',
				'action_label' => null,
				'action_url'   => null,
				'targets'      => array( 'php' => '>=8.3' ),
			),
			array(
				'id'           => 'warning-1',
				'severity'     => 'warning',
				'title'        => 'Beta warning',
				'summary'      => 'Affects beta.50 to beta.59.',
				'action_label' => null,
				'action_url'   => null,
				'targets'      => array(
					'booster' => '>=1.0.0-beta.50 <1.0.0-beta.60',
					'wp'      => '>=7.0',
				),
			),
			array(
				'id'           => 'critical-1',
				'severity'     => 'critical',
				'title'        => 'Critical fix',
				'summary'      => 'Applies to all versions.',
				'action_label' => 'Read advisory',
				'action_url'   => 'https://github.com/RocketsAreNostalgic/ran-booster/security/advisories/GHSA-aaaa-bbbb-cccc',
				'targets'      => array(),
			),
			array(
				'id'           => 'unmatched-1',
				'severity'     => 'critical',
				'title'        => 'Old PHP only',
				'summary'      => 'Does not match PHP 8.3.',
				'action_label' => null,
				'action_url'   => null,
				'targets'      => array( 'php' => '<8.3' ),
			),
		);

		$booster_wide = AdvisoryVerifier::filter_advisories( $advisories, 'booster_wide', '1.0.0-beta.58', '8.3.12+ubuntu', '7.0' );
		self::assertSame( array( 'critical-1', 'warning-1' ), array_column( $booster_wide, 'id' ) );

		$overview = AdvisoryVerifier::filter_advisories( $advisories, 'overview', '1.0.0-beta.58', '8.3.12+ubuntu', '7.0' );
		self::assertSame( array( 'critical-1', 'warning-1', 'notice-1' ), array_column( $overview, 'id' ) );

		$widget_upgraded = AdvisoryVerifier::filter_advisories( $advisories, 'dashboard_widget', '1.0.0-beta.60', '8.3.12', '7.0' );
		self::assertSame( array( 'critical-1', 'notice-1' ), array_column( $widget_upgraded, 'id' ) );
	}

	public function test_cli_signer_supports_32_byte_seed_and_round_trips_repository_source_manifest(): void {
		$seed    = random_bytes( SODIUM_CRYPTO_SIGN_SEEDBYTES );
		$keypair = sodium_crypto_sign_seed_keypair( $seed );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Ephemeral test seed and public key.
		$pubkey_b64 = base64_encode( sodium_crypto_sign_publickey( $keypair ) );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Ephemeral test seed.
		$seed_b64 = base64_encode( $seed );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read tracked repository advisory source manifest.
		$source_json = file_get_contents( dirname( __DIR__, 2 ) . '/advisories/source.json' );
		self::assertIsString( $source_json );

		$signed = AdvisorySigner::sign_source_json(
			$source_json,
			$seed_b64,
			1,
			'advisory-primary-2026',
			75,
			self::BASE_NOW,
			array( 'advisory-primary-2026' => $pubkey_b64 )
		);

		$verified = ( new AdvisoryVerifier( array( 'advisory-primary-2026' => $pubkey_b64 ) ) )->verify( $signed, self::BASE_NOW, 1 );
		self::assertTrue( $verified['valid'] );
		self::assertSame( array(), $verified['payload']['advisories'] );
	}
}
