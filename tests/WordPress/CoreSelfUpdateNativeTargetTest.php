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
use RAN\Logging\BoosterLogger;
use RAN\Logging\TemporaryDebugCapture;
use RAN\RepositoryProvider\RepositoryReleaseNativeTargetStatus;
use RAN\WordPress\CoreSelfUpdateNativeTarget;

#[CoversClass( CoreSelfUpdateNativeTarget::class )]
final class CoreSelfUpdateNativeTargetTest extends TestCase {

	public function test_delegates_registration_refresh_and_projects_a_metadata_only_offer(): void {
		$offer   = self::active_status(
			array(
				'candidate_tag'            => 'v1.1.0',
				'candidate_version'        => '1.1.0',
				'offered_release_identity' => 'release:42',
				'offered_version'          => '1.1.0',
			)
		);
		$updater = self::updater( $offer, true, true );
		$target  = new CoreSelfUpdateNativeTarget( $updater );

		self::assertTrue( $target->register() );
		self::assertTrue( $target->register() );
		self::assertSame( 2, $updater->registrations );

		$status = $target->status();
		self::assertInstanceOf( RepositoryReleaseNativeTargetStatus::class, $status );
		self::assertTrue( $status->active );
		self::assertSame( '1.1.0', $status->offered_version );
		self::assertSame( 'newer', $status->version_relationship );
		self::assertSame( 1_700_000_000, $status->last_check );
		self::assertSame( '', $status->failure_code );
		self::assertSame( '', $status->candidate_code );
		self::assertSame( '', $status->candidate_package_header_version );
		self::assertSame( '', $status->candidate_provider_release_id );

		self::assertTrue( $target->refresh() );
		self::assertSame( 1, $updater->refreshes );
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

		self::assertFalse( $status->active );
		self::assertSame( 'github_updater_runtime_environment_invalid', $status->failure_code );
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
		$mismatch  = array_merge(
			$candidate,
			array(
				'candidate_header_version'  => '1.1.0',
				'candidate_validation_code' => 'archive_version_mismatch',
			)
		);

		$invalid_cases = array(
			array( array( 'offered_version' => '1.1.0' ), array() ),
			array( array( 'last_native_outcome' => 'invalid' ), array() ),
			array( array(), array( 'last_native_outcome' ) ),
			array( array( 'unexpected' => null ), array( 'last_native_outcome' ) ),
			array( array( 'unexpected' => null ), array() ),
			array( array( 'candidate_tag' => 'v1.1.0' ), array() ),
			array( array_merge( $candidate, array( 'candidate_validation_code' => 'archive_identity_verified' ) ), array() ),
			array( array_merge( $mismatch, $offer ), array() ),
			array( array_merge( $candidate, array( 'candidate_header_version' => '1.1.0' ) ), array() ),
			array( array_merge( $candidate, array( 'installed_version' => null ) ), array() ),
			array( array_merge( $candidate, $offer, array( 'offered_version' => '1.2.0' ) ), array() ),
			array( array_merge( $candidate, $offer, array( 'relationship' => 'older' ) ), array() ),
		);
		foreach ( $invalid_cases as $case ) {
			$status = self::active_target_status( $case[0], $case[1] );
			self::assertFalse( $status->active );
			self::assertSame( 'github_updater_status_unavailable', $status->failure_code );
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
		self::assertTrue( $mismatch_cleared->active );
		self::assertSame( '', $mismatch_cleared->offered_version );
		self::assertSame( '1.1.0', self::active_target_status( array_merge( $candidate, $offer ) )->offered_version );

		$consumed = self::active_target_status( $candidate );
		self::assertTrue( $consumed->active );
		self::assertSame( '', $consumed->offered_version );
		self::assertSame( '', $consumed->candidate_code );
		self::assertSame( '', $consumed->candidate_package_header_version );
		self::assertSame( 'download_digest_mismatch', self::active_target_status( array_merge( $candidate, array( 'failure_code' => 'download_digest_mismatch' ) ) )->failure_code );
	}

	public function test_malformed_or_throwing_updater_state_fails_closed(): void {
		$malformed = new class() {
			/** @return array<string, mixed> */
			public function status(): array {
				return array( 'state' => 'active' );
			}

			public function refresh(): bool {
				throw new \RuntimeException( 'sensitive failure' );
			}
		};
		$target    = new CoreSelfUpdateNativeTarget( $malformed );

		self::assertSame( 'github_updater_status_unavailable', $target->status()->failure_code );
		self::assertFalse( $target->refresh() );

		$incompatible = new CoreSelfUpdateNativeTarget( new \stdClass() );
		self::assertFalse( $incompatible->register() );
		self::assertSame( 'github_updater_status_unavailable', $incompatible->status()->failure_code );
		self::assertFalse( $incompatible->refresh() );
	}

	public function test_throwing_updater_methods_log_secret_free_diagnostics_and_keep_fail_closed_returns(): void {
		$directory = sys_get_temp_dir() . '/ran-core-self-target-' . bin2hex( random_bytes( 8 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated capture fixture.
		self::assertTrue( mkdir( $directory, 0700 ) );
		$capture = new TemporaryDebugCapture( $directory . '/secrets.json' );
		$capture->start();
		BoosterLogger::configure_capture( $capture );
		try {
			$throwing = new class() {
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
			};
			$target   = new CoreSelfUpdateNativeTarget( $throwing );

			self::assertFalse( $target->register() );
			self::assertSame( 'github_updater_status_unavailable', $target->status()->failure_code );
			self::assertFalse( $target->refresh() );

			$lines = array_column( $capture->snapshot()['entries'], 'line' );
			self::assertCount( 3, $lines );
			foreach ( array( 'register', 'status', 'refresh' ) as $index => $operation ) {
				self::assertStringContainsString( '"operation":"' . $operation . '"', $lines[ $index ] );
				self::assertStringContainsString( '"step":"core_self_update_target"', $lines[ $index ] );
				self::assertStringContainsString( '"exception_class":"RuntimeException"', $lines[ $index ] );
				self::assertStringNotContainsString( 'ghp_secret_', $lines[ $index ] );
			}

			// Routine successful registration emits zero per-request boot logs (#1872).
			$routine = new CoreSelfUpdateNativeTarget( self::updater( array(), true, true ) );
			self::assertTrue( $routine->register() );
			self::assertCount( 3, $capture->snapshot()['entries'] );
			self::assertTrue( $routine->refresh() );

			// Abnormal registration failure and unavailable handles emit closed boundary lines (#1872).
			self::assertFalse( ( new CoreSelfUpdateNativeTarget( self::updater( array(), false ) ) )->register() );
			$unavailable = new CoreSelfUpdateNativeTarget( new \stdClass() );
			self::assertFalse( $unavailable->register() );
			self::assertFalse( $unavailable->refresh() );

			$all_lines = array_column( $capture->snapshot()['entries'], 'line' );
			self::assertCount( 7, $all_lines );
			foreach ( array( 'refreshed', 'not_registered', 'unavailable', 'unavailable' ) as $offset => $outcome ) {
				self::assertStringContainsString( '"outcome_code":"' . $outcome . '"', $all_lines[ 3 + $offset ] );
			}
		} finally {
			BoosterLogger::configure_capture( null );
			foreach ( (array) glob( $directory . '/*' ) as $file ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Isolated capture fixture.
				unlink( (string) $file );
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Isolated capture fixture.
			rmdir( $directory );
		}
	}

	/**
	 * @param array<string, mixed> $overrides Native status fields overriding the idle baseline.
	 * @param list<string>         $omit      Native status keys to remove from the baseline.
	 */
	private static function active_target_status( array $overrides = array(), array $omit = array() ): RepositoryReleaseNativeTargetStatus {
		return ( new CoreSelfUpdateNativeTarget( self::updater( self::active_status( $overrides, $omit ) ) ) )->status();
	}

	/**
	 * @param array<string, mixed> $overrides Native status fields overriding the idle baseline.
	 * @param list<string>         $omit      Native status keys to remove from the baseline.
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
	 * @param array<string, mixed> $status Status payload returned by status().
	 * @return object{registrations: int, refreshes: int}
	 */
	private static function updater( array $status = array(), bool $register_result = true, bool $refresh_result = false ): object {
		return new class( $status, $register_result, $refresh_result ) {
			public int $registrations = 0;
			public int $refreshes     = 0;

			/** @param array<string, mixed> $status Status payload returned by status(). */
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
