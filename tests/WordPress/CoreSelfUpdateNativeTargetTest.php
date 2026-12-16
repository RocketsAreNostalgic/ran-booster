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
		$updater = new class() {
			public int $registrations = 0;
			public int $refreshes     = 0;

			public function register(): bool {
				++$this->registrations;

				return true;
			}

			/** @return array<string, mixed> */
			public function status(): array {
				return array(
					'state'                => 'active',
					'declaration_accepted' => true,
					'hooks_registered'     => true,
					'code'                 => 'target_active',
					'native'               => array(
						'candidate_header_version'  => null,
						'candidate_tag'             => 'v1.1.0',
						'candidate_validation_code' => null,
						'candidate_version'         => '1.1.0',
						'failure_code'              => null,
						'installed_version'         => '1.0.0',
						'last_check'                => 1_700_000_000,
						'last_native_outcome'       => null,
						'offered_release_identity'  => 'release:42',
						'offered_version'           => '1.1.0',
						'relationship'              => 'newer',
					),
				);
			}

			public function refresh(): bool {
				++$this->refreshes;

				return true;
			}
		};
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
		$updater = new class() {
			public function register(): bool {
				return true;
			}

			/** @return array<string, mixed> */
			public function status(): array {
				return array(
					'state'                => 'inactive',
					'declaration_accepted' => true,
					'hooks_registered'     => false,
					'code'                 => 'runtime_environment_invalid',
					'native'               => null,
				);
			}

			public function refresh(): bool {
				return false;
			}
		};

		$status = ( new CoreSelfUpdateNativeTarget( $updater ) )->status();

		self::assertFalse( $status->active );
		self::assertSame( 'github_updater_runtime_environment_invalid', $status->failure_code );
	}

	public function test_rejects_incomplete_release_and_candidate_identity_tuples(): void {
		$updater = new class() {
			/** @var array<string, mixed> */
			public array $native = array(
				'candidate_header_version'  => null,
				'candidate_tag'             => null,
				'candidate_validation_code' => null,
				'candidate_version'         => null,
				'failure_code'              => null,
				'installed_version'         => '1.0.0',
				'last_check'                => 1_700_000_000,
				'last_native_outcome'       => null,
				'offered_release_identity'  => null,
				'offered_version'           => '1.1.0',
				'relationship'              => 'newer',
			);

			public function register(): bool {
				return true;
			}

			/** @return array<string, mixed> */
			public function status(): array {
				return array(
					'state'                => 'active',
					'declaration_accepted' => true,
					'hooks_registered'     => true,
					'code'                 => 'target_active',
					'native'               => $this->native,
				);
			}

			public function refresh(): bool {
				return false;
			}
		};
		$target  = new CoreSelfUpdateNativeTarget( $updater );

		$status = $target->status();
		self::assertFalse( $status->active );
		self::assertSame( 'github_updater_status_unavailable', $status->failure_code );

		$updater->native['offered_version']     = null;
		$updater->native['last_native_outcome'] = array(
			'outcome'            => 'verified_success',
			'source'             => 'release_updater',
			'wordpress_code'     => null,
			'release_identity'   => '42',
			'version'            => '1.0.0',
			'last_observed_step' => 'completion_observed',
			'recorded_at'        => 1_700_000_000,
		);
		self::assertTrue( $target->status()->active );
		self::assertArrayNotHasKey( 'last_native_outcome', get_object_vars( $target->status() ) );
		$updater->native['last_native_outcome'] = 'invalid';
		self::assertFalse( $target->status()->active );
		unset( $updater->native['last_native_outcome'] );
		self::assertFalse( $target->status()->active );
		$updater->native['unexpected'] = null;
		self::assertFalse( $target->status()->active );
		$updater->native['last_native_outcome'] = null;
		self::assertFalse( $target->status()->active );
		unset( $updater->native['unexpected'] );
		self::assertTrue( $target->status()->active );
		$updater->native['candidate_tag'] = 'v1.1.0';
		$status                           = $target->status();
		self::assertFalse( $status->active );
		self::assertSame( 'github_updater_status_unavailable', $status->failure_code );

		$updater->native['candidate_validation_code'] = 'archive_identity_verified';
		$updater->native['candidate_version']         = '1.1.0';
		$status                                       = $target->status();
		self::assertFalse( $status->active );
		self::assertSame( 'github_updater_status_unavailable', $status->failure_code );

		$updater->native['candidate_header_version'] = '1.1.0';
		$updater->native['offered_release_identity'] = 'release:42';
		$updater->native['offered_version']          = '1.1.0';
		self::assertSame( '1.1.0', $target->status()->offered_version );

		$updater->native['candidate_validation_code'] = 'archive_version_mismatch';
		self::assertFalse( $target->status()->active );
		$updater->native['offered_release_identity'] = null;
		$updater->native['offered_version']          = null;
		self::assertTrue( $target->status()->active );
		self::assertSame( '', $target->status()->offered_version );

		$updater->native['candidate_validation_code'] = null;
		self::assertFalse( $target->status()->active );
		$updater->native['candidate_header_version'] = null;
		$updater->native['offered_release_identity'] = 'release:42';
		$updater->native['offered_version']          = '1.1.0';
		self::assertSame( '1.1.0', $target->status()->offered_version );

		$updater->native['offered_release_identity'] = null;
		$updater->native['offered_version']          = null;
		$consumed                                    = $target->status();
		self::assertTrue( $consumed->active );
		self::assertSame( '', $consumed->offered_version );
		self::assertSame( '', $consumed->candidate_code );
		self::assertSame( '', $consumed->candidate_package_header_version );
		$updater->native['failure_code'] = 'download_digest_mismatch';
		self::assertSame( 'download_digest_mismatch', $target->status()->failure_code );
		$updater->native['failure_code']      = null;
		$updater->native['installed_version'] = null;
		self::assertFalse( $target->status()->active );
		$updater->native['installed_version']        = '1.0.0';
		$updater->native['offered_release_identity'] = 'release:42';
		$updater->native['offered_version']          = '1.2.0';
		self::assertFalse( $target->status()->active );
		$updater->native['offered_version'] = '1.1.0';
		$updater->native['relationship']    = 'older';
		self::assertFalse( $target->status()->active );
	}

	public function test_malformed_or_throwing_updater_state_fails_closed(): void {
		$malformed = new class() {
			public function register(): bool {
				return true;
			}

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
			self::assertStringContainsString( '"operation":"register"', $lines[0] );
			self::assertStringContainsString( '"operation":"status"', $lines[1] );
			self::assertStringContainsString( '"operation":"refresh"', $lines[2] );
			foreach ( $lines as $line ) {
				self::assertStringContainsString( '"step":"core_self_update_target"', $line );
				self::assertStringContainsString( '"exception_class":"RuntimeException"', $line );
				self::assertStringNotContainsString( 'ghp_secret_', $line );
			}

			// Routine successful registration emits zero per-request boot logs (#1872).
			$routine = new CoreSelfUpdateNativeTarget(
				new class() {
					public function register(): bool {
						return true;
					}

					public function refresh(): bool {
						return true;
					}
				}
			);
			self::assertTrue( $routine->register() );
			self::assertCount( 3, $capture->snapshot()['entries'] );
			self::assertTrue( $routine->refresh() );

			// Abnormal registration failure and unavailable handles emit closed boundary lines (#1872).
			$not_registered = new CoreSelfUpdateNativeTarget(
				new class() {
					public function register(): bool {
						return false;
					}
				}
			);
			self::assertFalse( $not_registered->register() );
			$unavailable = new CoreSelfUpdateNativeTarget( new \stdClass() );
			self::assertFalse( $unavailable->register() );
			self::assertFalse( $unavailable->refresh() );
			$all_lines = array_column( $capture->snapshot()['entries'], 'line' );
			self::assertCount( 7, $all_lines );
			self::assertStringContainsString( '"outcome_code":"refreshed"', $all_lines[3] );
			self::assertStringContainsString( '"outcome_code":"not_registered"', $all_lines[4] );
			self::assertStringContainsString( '"outcome_code":"unavailable"', $all_lines[5] );
			self::assertStringContainsString( '"outcome_code":"unavailable"', $all_lines[6] );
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
}
