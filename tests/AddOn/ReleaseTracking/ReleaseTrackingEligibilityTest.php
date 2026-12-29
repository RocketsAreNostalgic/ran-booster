<?php

declare(strict_types=1);

namespace RAN\Tests\AddOn\ReleaseTracking;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RAN\AddOn\ReleaseTracking\ReleaseTrackingEligibility;
use RAN\AddOn\ReleaseTracking\ReleaseTrackingPreflight;
use RAN\Tests\Support\AssertsExceptions;

final class ReleaseTrackingEligibilityTest extends TestCase {
	use AssertsExceptions;

	public function test_folder_bounds_apply_to_eligibility_and_preflight(): void {
		foreach ( array( 100, 101, 191 ) as $length ) {
			$root = str_repeat( 'A', $length );
			self::assertSame( $root, ( new ReleaseTrackingEligibility( ReleaseTrackingEligibility::ELIGIBLE, '', $root ) )->package_root() );
			self::assertSame( $root, ( new ReleaseTrackingPreflight( ReleaseTrackingPreflight::READY, $root, '1.2.3', 'https://example.com/release' ) )->package_root() );
		}
		self::assert_throws(
			InvalidArgumentException::class,
			static fn (): ReleaseTrackingEligibility => new ReleaseTrackingEligibility( ReleaseTrackingEligibility::ELIGIBLE, '', str_repeat( 'A', 192 ) ),
			'Oversized folder accepted.'
		);
		self::assert_throws(
			InvalidArgumentException::class,
			static fn (): ReleaseTrackingPreflight => new ReleaseTrackingPreflight( ReleaseTrackingPreflight::READY, str_repeat( 'A', 192 ), '1.2.3', 'https://example.com/release' ),
			'Oversized folder accepted.'
		);
	}

	public function test_eligibility_projects_safe_guidance_and_ran_updater_ineligibility(): void {
		$eligible = new ReleaseTrackingEligibility( ReleaseTrackingEligibility::ELIGIBLE, 'https://github.com/example/example', 'example' );
		self::assertTrue( $eligible->eligible() );
		self::assertSame( 'example', $eligible->package_root() );

		$ineligible = new ReleaseTrackingEligibility( ReleaseTrackingEligibility::TARGET_ALREADY_USES_RAN_UPDATER, 'https://github.com/example/example', 'example' );
		self::assertFalse( $ineligible->eligible() );
		self::assertSame( ReleaseTrackingEligibility::TARGET_ALREADY_USES_RAN_UPDATER, $ineligible->code() );
	}

	public function test_preflight_projects_validated_facts_named_defaults_and_reason_allowlist(): void {
		$ready = new ReleaseTrackingPreflight( ReleaseTrackingPreflight::READY, 'example', '1.2.3', 'https://github.com/example/example/releases/tag/v1.2.3' );
		self::assertSame(
			array( true, 'example', '1.2.3', 'https://github.com/example/example/releases/tag/v1.2.3' ),
			array( $ready->ready(), $ready->package_root(), $ready->latest_version(), $ready->release_url() )
		);

		$mismatch = new ReleaseTrackingPreflight( ReleaseTrackingPreflight::RELEASE_VERSION_MISMATCH, 'example', '2.1.0', 'https://github.com/example/example/releases/tag/v2.1.0', 'v2.1.0', '2.0.0' );
		self::assertSame( array( false, 'v2.1.0', '2.0.0' ), array( $mismatch->ready(), $mismatch->release_tag(), $mismatch->package_header_version() ) );

		$named = new ReleaseTrackingPreflight(
			reason_code: 'release_version_mismatch',
			package_header_version: '1.2.0',
			release_tag: 'v2.0.0',
			release_url: 'https://example.com/releases/tag/v2.0.0',
			latest_version: '2.0.0',
			package_root: 'example',
			code: ReleaseTrackingPreflight::RELEASE_VERSION_MISMATCH,
			version_relationship: 'newer'
		);
		self::assertSame(
			array( 'release_version_mismatch', 'release_version_mismatch', false, 'example', '2.0.0', 'https://example.com/releases/tag/v2.0.0', 'v2.0.0', '1.2.0', 'newer' ),
			array( $named->code(), $named->reason_code(), $named->ready(), $named->package_root(), $named->latest_version(), $named->release_url(), $named->release_tag(), $named->package_header_version(), $named->version_relationship() )
		);

		$defaults = new ReleaseTrackingPreflight( code: ReleaseTrackingPreflight::READY, package_root: 'example' );
		self::assertSame(
			array( 'ready', '', true, '', '', '', '', '' ),
			array( $defaults->code(), $defaults->reason_code(), $defaults->ready(), $defaults->latest_version(), $defaults->release_url(), $defaults->release_tag(), $defaults->package_header_version(), $defaults->version_relationship() )
		);

		self::assertSame( 'invalid_release', ( new ReleaseTrackingPreflight( ReleaseTrackingPreflight::INVALID_RELEASE_ASSETS, 'example', reason_code: 'invalid_release' ) )->reason_code() );
		self::assert_throws(
			InvalidArgumentException::class,
			static fn (): ReleaseTrackingPreflight => new ReleaseTrackingPreflight( ReleaseTrackingPreflight::PREFLIGHT_UNAVAILABLE, 'example', reason_code: 'provider_secret_detail' )
		);
	}

	#[TestWith( array( "https://example.com/releases/tag/v1.2.3\nsecret" ), 'newline' )]
	#[TestWith( array( 'https://example.com/releases/tag/v1.2.3 secret' ), 'space' )]
	#[TestWith( array( 'https://user:password@example.com/releases/tag/v1.2.3' ), 'credentials' )]
	#[TestWith( array( 'http://example.com/releases/tag/v1.2.3' ), 'http scheme' )]
	#[TestWith( array( 'https://example.com' ), 'missing path' )]
	#[TestWith( array( 'https://invalid_host.example/releases/tag/v1.2.3' ), 'invalid host' )]
	public function test_preflight_rejects_unsafe_release_urls( string $url ): void {
		self::assert_throws(
			InvalidArgumentException::class,
			static fn (): ReleaseTrackingPreflight => new ReleaseTrackingPreflight( ReleaseTrackingPreflight::READY, 'example', '1.2.3', $url ),
			'Unsafe provider release URLs must be rejected.'
		);
	}
}
