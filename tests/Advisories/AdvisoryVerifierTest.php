<?php
/**
 * Unit tests for AdvisorySeverity and AdvisoryVerifier.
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

/** Verifies closed severity taxonomy, pinned Ed25519 keys, epoch-bounded anti-rollback, URL pinning, and version matching. */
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

	public function test_two_key_verifier_accepts_primary_and_backup_and_rejects_tampering_or_rogue_keys(): void {
		$primary  = sodium_crypto_sign_keypair();
		$backup   = sodium_crypto_sign_keypair();
		$rogue    = sodium_crypto_sign_keypair();
		$keys     = AdvisoryTestHelper::public_key_map(
			array(
				'advisory-primary-2026' => $primary,
				'advisory-backup-2026'  => $backup,
			)
		);
		$verifier = new AdvisoryVerifier( $keys );
		$items    = array(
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
		);

		$primary_doc = AdvisoryTestHelper::sign_document( $primary, $items, self::BASE_NOW, 'advisory-primary-2026', 75 );
		$verified_1  = $verifier->verify( $primary_doc, self::BASE_NOW + 60, self::BASE_NOW );
		self::assertTrue( $verified_1['valid'] );
		self::assertSame( 'advisory-primary-2026', $verified_1['key_id'] );
		self::assertSame( self::BASE_NOW, $verified_1['payload']['sequence'] );

		$backup_doc = AdvisoryTestHelper::sign_document( $backup, $items, self::BASE_NOW + 60, 'advisory-backup-2026', 60 );
		$verified_2 = $verifier->verify( $backup_doc, self::BASE_NOW + 60, self::BASE_NOW );
		self::assertTrue( $verified_2['valid'] );
		self::assertSame( 'advisory-backup-2026', $verified_2['key_id'] );
		self::assertSame( self::BASE_NOW + 60, $verified_2['payload']['sequence'] );

		$tampered = str_replace( 'Urgent security update required', 'Tampered title', $primary_doc );
		self::assertSame(
			array(
				'valid' => false,
				'code'  => 'signature_invalid',
			),
			$verifier->verify( $tampered, self::BASE_NOW + 60, 0 )
		);

		$rogue_doc = AdvisoryTestHelper::sign_document( $rogue, $items, self::BASE_NOW, 'advisory-primary-2026', 75 );
		self::assertSame(
			array(
				'valid' => false,
				'code'  => 'signature_invalid',
			),
			$verifier->verify( $rogue_doc, self::BASE_NOW + 60, 0 )
		);
	}

	public function test_verifier_enforces_epoch_bounded_sequence_expiry_window_and_backup_recovery(): void {
		$primary  = sodium_crypto_sign_keypair();
		$backup   = sodium_crypto_sign_keypair();
		$keys     = AdvisoryTestHelper::public_key_map(
			array(
				'advisory-primary-2026' => $primary,
				'advisory-backup-2026'  => $backup,
			)
		);
		$verifier = new AdvisoryVerifier( $keys );

		// Compromised primary signing PHP_INT_MAX sequence is rejected by epoch equality.
		$poisoned_max = AdvisoryTestHelper::sign_document( $primary, array(), self::BASE_NOW, 'advisory-primary-2026', 60, PHP_INT_MAX );
		self::assertSame(
			array(
				'valid' => false,
				'code'  => 'invalid_sequence',
			),
			$verifier->verify( $poisoned_max, self::BASE_NOW, 0 )
		);

		// Compromised primary signing far-future issued_at == sequence beyond skew is rejected.
		$far_future = AdvisoryTestHelper::sign_document( $primary, array(), self::BASE_NOW + 301, 'advisory-primary-2026', 60 );
		self::assertSame(
			array(
				'valid' => false,
				'code'  => 'not_yet_valid',
			),
			$verifier->verify( $far_future, self::BASE_NOW, 0 )
		);

		// Offline backup key still succeeds cleanly at current epoch.
		$backup_doc = AdvisoryTestHelper::sign_document( $backup, array(), self::BASE_NOW + 10, 'advisory-backup-2026', 60 );
		self::assertTrue( $verifier->verify( $backup_doc, self::BASE_NOW + 10, self::BASE_NOW )['valid'] );

		// Valid at exact expires_at boundary, expired 1 second later, rollback rejected.
		self::assertTrue( $verifier->verify( $backup_doc, self::BASE_NOW + 10 + ( 60 * 86400 ), self::BASE_NOW + 10 )['valid'] );
		self::assertSame(
			array(
				'valid' => false,
				'code'  => 'expired',
			),
			$verifier->verify( $backup_doc, self::BASE_NOW + 10 + ( 60 * 86400 ) + 1, self::BASE_NOW + 10 )
		);
		self::assertSame(
			array(
				'valid' => false,
				'code'  => 'sequence_rollback',
			),
			$verifier->verify( $backup_doc, self::BASE_NOW + 20, self::BASE_NOW + 11 )
		);

		foreach ( array( 59, 91 ) as $bad_days ) {
			self::assertSame(
				array(
					'valid' => false,
					'code'  => 'invalid_validity_window',
				),
				AdvisoryVerifier::normalize_payload(
					array(
						'sequence'   => self::BASE_NOW,
						'issued_at'  => gmdate( 'Y-m-d\TH:i:s\Z', self::BASE_NOW ),
						'expires_at' => gmdate( 'Y-m-d\TH:i:s\Z', self::BASE_NOW + ( $bad_days * 86400 ) ),
						'advisories' => array(),
					)
				)
			);
		}
	}

	public function test_verifier_rejects_marketing_severity_and_unknown_fields(): void {
		$base = array(
			'sequence'   => self::BASE_NOW,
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
			'empty port rejected'        => array( 'https://github.com:/RocketsAreNostalgic/ran-booster', false ),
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

	/** @return array<string, array{0: array{booster?: string, php?: string, wp?: string}, 1: string, 2: string, 3: string, 4: bool}> */
	public static function version_target_provider(): array {
		return array(
			'two-part WP matches 3-part bound'      => array( array( 'wp' => '>=7.2.0' ), '1.0.0-beta.60', '8.3.0', '7.2', true ),
			'wp src checkout matches major.minor'   => array( array( 'wp' => '>=7.2.0' ), '1.0.0-beta.60', '8.3.0', '7.2-src', true ),
			'wp RC src checkout stays pre-release'  => array( array( 'wp' => '<7.0.0 >=7.0.0-rc.1' ), '1.0.0-beta.60', '8.3.0', '7.0-RC2-src', true ),
			'debian tilde suffix stripped'          => array( array( 'php' => '>=8.4.1 <8.5.0' ), '1.0.0-beta.60', '8.4.1~deb12u1', '7.0', true ),
			'debian tilde rc preserves pre-release' => array( array( 'php' => '<8.5.0 >=8.5.0-rc.1' ), '1.0.0-beta.60', '8.5.0~rc1-1', '7.0', true ),
			'cloudlinux vendor suffix stripped'     => array( array( 'php' => '>=8.3.30' ), '1.0.0-beta.60', '8.3.30-cloudlinux', '7.0', true ),
			'nmm vendor suffix stripped'            => array( array( 'php' => '>=8.3.12' ), '1.0.0-beta.60', '8.3.12-nmm1', '7.0', true ),
			'ubuntu revision suffix stripped'       => array( array( 'php' => '>=8.3.6' ), '1.0.0-beta.60', '8.3.6-0ubuntu0.24.04.1', '7.0', true ),
			'php RC tag compares below stable'      => array( array( 'php' => '<8.5.0 >=8.5.0-beta.1' ), '1.0.0-beta.60', '8.5.0RC1', '7.0', true ),
			'php RC tag excluded by stable floor'   => array( array( 'php' => '>=8.5.0' ), '1.0.0-beta.60', '8.5.0RC1', '7.0', false ),
			'wp nightly beta compares below stable' => array( array( 'wp' => '<7.0.0' ), '1.0.0-beta.60', '8.3.0', '7.0-beta1-59812', true ),
			'booster prerelease range matches'      => array( array( 'booster' => '>=1.0.0-beta.50 <1.0.0-beta.60' ), '1.0.0-beta.58', '8.3.12+ubuntu', '7.0', true ),
		);
	}

	/** @param array{booster?: string, php?: string, wp?: string} $targets */
	#[DataProvider( 'version_target_provider' )]
	public function test_version_matching_normalizes_two_part_distro_and_prerelease_versions(
		array $targets,
		string $booster,
		string $php,
		string $wp,
		bool $expected
	): void {
		self::assertSame( $expected, AdvisoryVerifier::matches_targets( $targets, $booster, $php, $wp ) );
	}

	public function test_filter_advisories_orders_by_severity_and_respects_surface_placement(): void {
		$advisories = array(
			array(
				'id'           => 'notice-1',
				'severity'     => 'notice',
				'title'        => 'Note',
				'summary'      => 'PHP 8.3+.',
				'action_label' => null,
				'action_url'   => null,
				'targets'      => array( 'php' => '>=8.3' ),
			),
			array(
				'id'           => 'warning-1',
				'severity'     => 'warning',
				'title'        => 'Warn',
				'summary'      => 'Pre-beta.60.',
				'action_label' => null,
				'action_url'   => null,
				'targets'      => array( 'booster' => '<1.0.0-beta.60' ),
			),
			array(
				'id'           => 'critical-1',
				'severity'     => 'critical',
				'title'        => 'Crit',
				'summary'      => 'All.',
				'action_label' => null,
				'action_url'   => null,
				'targets'      => array(),
			),
		);

		self::assertSame( array( 'critical-1', 'warning-1' ), array_column( AdvisoryVerifier::filter_advisories( $advisories, 'booster_wide', '1.0.0-beta.58', '8.3.12+ubuntu', '7.0' ), 'id' ) );
		self::assertSame( array( 'critical-1', 'warning-1', 'notice-1' ), array_column( AdvisoryVerifier::filter_advisories( $advisories, 'overview', '1.0.0-beta.58', '8.3.12+ubuntu', '7.0' ), 'id' ) );
		self::assertSame( array( 'critical-1', 'notice-1' ), array_column( AdvisoryVerifier::filter_advisories( $advisories, 'dashboard_widget', '1.0.0-beta.60', '8.3.12', '7.0' ), 'id' ) );
	}
}
