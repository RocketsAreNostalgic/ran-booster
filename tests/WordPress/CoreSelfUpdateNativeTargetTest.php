<?php
/**
 * Unit tests for CoreSelfUpdateNativeTarget delegation, fail-closed status, and exception logging.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\WordPress;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RAN\RepositoryProvider\RepositoryReleaseNativeTargetStatus;
use RAN\Tests\Support\CapturesBoosterLog;
use RAN\WordPress\CoreSelfUpdateNativeTarget;

/** Verifies CoreSelfUpdateNativeTarget delegation, status validation, and secret-free exception logging. */
#[CoversClass( CoreSelfUpdateNativeTarget::class )]
final class CoreSelfUpdateNativeTargetTest extends TestCase {
	use CapturesBoosterLog;

	public function test_delegates_registration_refresh_and_projects_a_metadata_only_offer(): void {
		$updater = self::updater(
			self::active_status(
				array(
					'candidate_tag'            => 'v1.1.0',
					'candidate_version'        => '1.1.0',
					'offered_release_identity' => 'release:42',
					'offered_version'          => '1.1.0',
				)
			),
			true,
			true
		);
		$target  = new CoreSelfUpdateNativeTarget( $updater );

		self::assertSame( array( true, true, 2 ), array( $target->register(), $target->register(), $updater->registrations ) );
		$status = $target->status();
		self::assertSame(
			array( true, '1.1.0', 'newer', 1_700_000_000, '', '', '', '' ),
			array( $status->active, $status->offered_version, $status->version_relationship, $status->last_check, $status->failure_code, $status->candidate_code, $status->candidate_package_header_version, $status->candidate_provider_release_id )
		);
		self::assertSame( array( true, 1 ), array( $target->refresh(), $updater->refreshes ) );
	}

	public function test_preserves_existing_inactive_updater_diagnostic_code(): void {
		$status = ( new CoreSelfUpdateNativeTarget(
			self::updater(
				array(
					'state'                => 'inactive',
					'declaration_accepted' => true,
					'hooks_registered'     => false,
					'code'                 => 'runtime_environment_invalid',
					'native'               => null,
				)
			)
		) )->status();

		self::assertSame( array( false, 'github_updater_runtime_environment_invalid' ), array( $status->active, $status->failure_code ) );
	}

	public function test_rejects_incomplete_release_and_candidate_identity_tuples(): void {
		$candidate = array(
			'candidate_tag'     => 'v1.1.0',
			'candidate_version' => '1.1.0',
		);
		$offer     = array(
			'offered_release_identity' => 'release:42',
			'offered_version'          => '1.1.0',
		);
		$mismatch  = $candidate + array(
			'candidate_header_version'  => '1.1.0',
			'candidate_validation_code' => 'archive_version_mismatch',
		);

		foreach ( array(
			array( array( 'offered_version' => '1.1.0' ), array() ),
			array( array( 'last_native_outcome' => 'invalid' ), array() ),
			array( array(), array( 'last_native_outcome' ) ),
			array( array( 'unexpected' => null ), array( 'last_native_outcome' ) ),
			array( array( 'unexpected' => null ), array() ),
			array( array( 'candidate_tag' => 'v1.1.0' ), array() ),
			array( $candidate + array( 'candidate_validation_code' => 'archive_identity_verified' ), array() ),
			array( $mismatch + $offer, array() ),
			array( $candidate + array( 'candidate_header_version' => '1.1.0' ), array() ),
			array( $candidate + array( 'installed_version' => null ), array() ),
			array( array_merge( $candidate, $offer, array( 'offered_version' => '1.2.0' ) ), array() ),
			array( array_merge( $candidate, $offer, array( 'relationship' => 'older' ) ), array() ),
		) as [ $overrides, $omit ] ) {
			$status = self::active_target_status( $overrides, $omit );
			self::assertSame( array( false, 'github_updater_status_unavailable' ), array( $status->active, $status->failure_code ) );
		}

		$with_outcome = self::active_target_status(
			array(
				'last_native_outcome' => array(
					'outcome'            => 'verified_success',
					'source'             => 'release_updater',
					'wordpress_code'     => null,
					'release_identity'   => '42',
					'version'            => '1.0.0',
					'last_observed_step' => 'completion_observed',
					'recorded_at'        => 1_700_000_000,
				),
			)
		);
		self::assertTrue( $with_outcome->active );
		self::assertArrayNotHasKey( 'last_native_outcome', get_object_vars( $with_outcome ) );
		self::assertTrue( self::active_target_status()->active );
		self::assertSame( '1.1.0', self::active_target_status( array_merge( $mismatch, $offer, array( 'candidate_validation_code' => 'archive_identity_verified' ) ) )->offered_version );

		$mismatch_cleared = self::active_target_status( $mismatch );
		self::assertSame( array( true, '' ), array( $mismatch_cleared->active, $mismatch_cleared->offered_version ) );
		self::assertSame( '1.1.0', self::active_target_status( $candidate + $offer )->offered_version );

		$consumed = self::active_target_status( $candidate );
		self::assertSame( array( true, '', '', '' ), array( $consumed->active, $consumed->offered_version, $consumed->candidate_code, $consumed->candidate_package_header_version ) );
		self::assertSame( 'download_digest_mismatch', self::active_target_status( $candidate + array( 'failure_code' => 'download_digest_mismatch' ) )->failure_code );
	}

	public function test_malformed_or_throwing_updater_state_fails_closed(): void {
		$target = new CoreSelfUpdateNativeTarget(
			new class() {
				/** @return array<string, mixed> */
				public function status(): array {
					return array( 'state' => 'active' );
				}
				public function refresh(): bool {
					throw new \RuntimeException( 'sensitive failure' );
				}
			}
		);
		self::assertSame( array( 'github_updater_status_unavailable', false ), array( $target->status()->failure_code, $target->refresh() ) );

		$incompatible = new CoreSelfUpdateNativeTarget( new \stdClass() );
		self::assertSame( array( false, 'github_updater_status_unavailable', false ), array( $incompatible->register(), $incompatible->status()->failure_code, $incompatible->refresh() ) );
	}

	public function test_throwing_updater_methods_log_secret_free_diagnostics_and_keep_fail_closed_returns(): void {
		$this->start_log_capture();
		try {
			$target = new CoreSelfUpdateNativeTarget(
				new class() {
					public function register(): bool {
						throw new \RuntimeException( 'ghp_secret_register_failure_1234567890' );
					}
					/** @return array<string, mixed> */
					public function status(): array {
						throw new \RuntimeException( 'ghp_secret_status_failure_1234567890' );
					}
					public function refresh(): bool {
						throw new \RuntimeException( 'ghp_secret_refresh_failure_1234567890' );
					}
				}
			);
			self::assertSame( array( false, 'github_updater_status_unavailable', false ), array( $target->register(), $target->status()->failure_code, $target->refresh() ) );

			$lines = $this->captured_log_lines();
			self::assertCount( 3, $lines );
			foreach ( array( 'register', 'status', 'refresh' ) as $index => $operation ) {
				self::assertStringContainsString( '"operation":"' . $operation . '"', $lines[ $index ] );
				self::assertStringContainsString( '"step":"core_self_update_target"', $lines[ $index ] );
				self::assertStringContainsString( '"exception_class":"RuntimeException"', $lines[ $index ] );
				self::assertStringNotContainsString( 'ghp_secret_', $lines[ $index ] );
			}

			// Routine successful registration emits zero per-request boot logs; abnormal outcomes still log.
			$routine = new CoreSelfUpdateNativeTarget( self::updater( array(), true, true ) );
			self::assertTrue( $routine->register() );
			self::assertCount( 3, $this->captured_log_lines() );
			self::assertTrue( $routine->refresh() );
			self::assertFalse( ( new CoreSelfUpdateNativeTarget( self::updater( array(), false ) ) )->register() );
			$unavailable = new CoreSelfUpdateNativeTarget( new \stdClass() );
			self::assertSame( array( false, false ), array( $unavailable->register(), $unavailable->refresh() ) );

			$all_lines = $this->captured_log_lines();
			self::assertCount( 7, $all_lines );
			foreach ( array( 'refreshed', 'not_registered', 'unavailable', 'unavailable' ) as $offset => $outcome ) {
				self::assertStringContainsString( '"outcome_code":"' . $outcome . '"', $all_lines[ 3 + $offset ] );
			}
		} finally {
			$this->stop_log_capture();
		}
	}

	/**
	 * @param array<string, mixed> $overrides
	 * @param list<string>         $omit
	 */
	private static function active_target_status( array $overrides = array(), array $omit = array() ): RepositoryReleaseNativeTargetStatus {
		return ( new CoreSelfUpdateNativeTarget( self::updater( self::active_status( $overrides, $omit ) ) ) )->status();
	}

	/**
	 * @param array<string, mixed> $overrides
	 * @param list<string>         $omit
	 * @return array<string, mixed>
	 */
	private static function active_status( array $overrides = array(), array $omit = array() ): array {
		$native = array_merge(
			array(
				'candidate_header_version'  => null,
				'candidate_tag'             => null,
				'candidate_validation_code' => null,
				'candidate_version'         => null,
				'failure_code'              => null,
				'installed_version'         => '1.0.0',
				'last_check'                => 1_700_000_000,
				'last_native_outcome'       => null,
				'offered_release_identity'  => null,
				'offered_version'           => null,
				'relationship'              => 'newer',
			),
			$overrides
		);

		return array(
			'state'                => 'active',
			'declaration_accepted' => true,
			'hooks_registered'     => true,
			'code'                 => 'target_active',
			'native'               => array_diff_key( $native, array_flip( $omit ) ),
		);
	}

	/**
	 * @param array<string, mixed> $status
	 * @return object{registrations: int, refreshes: int}
	 */
	private static function updater( array $status = array(), bool $register_result = true, bool $refresh_result = false ): object {
		return new class( $status, $register_result, $refresh_result ) {
			public int $registrations = 0;
			public int $refreshes     = 0;
			/** @param array<string, mixed> $status */
			public function __construct( private readonly array $status, private readonly bool $register_result, private readonly bool $refresh_result ) {}
			public function register(): bool {
				++$this->registrations;
				return $this->register_result;
			}
			/** @return array<string, mixed> */
			public function status(): array {
				return $this->status;
			}
			public function refresh(): bool {
				++$this->refreshes;
				return $this->refresh_result;
			}
		};
	}
}
