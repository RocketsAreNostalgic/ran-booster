<?php
/** Exercises passive Core self-update status normalization and failure containment. */

declare(strict_types=1);

namespace RAN\Tests\Troubleshooting;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RAN\RepositoryProvider\RepositoryReleaseNativeTarget;
use RAN\RepositoryProvider\RepositoryReleaseNativeTargetStatus;
use RAN\Troubleshooting\CoreSelfUpdateStatus;
use RAN\WordPress\CoreSelfUpdateCheck;
use RAN\WordPress\CoreSelfUpdatePolicy;
use RuntimeException;
use Throwable;

/** Pins CoreSelfUpdateStatus passive diagnostics, failure containment, and policy refresh. */
#[CoversClass( CoreSelfUpdateStatus::class )]
final class CoreSelfUpdateStatusTest extends TestCase {

	public function test_returns_only_bounded_passive_target_state(): void {
		$status = self::diagnostics_for(
			self::native_target(
				new RepositoryReleaseNativeTargetStatus(
					active: true,
					offered_version: '1.2.4',
					version_relationship: 'newer',
					last_check: 1_700_000_000,
					failure_code: 'neutral_target_unavailable'
				)
			)
		);

		self::assertSame( 'disabled', $status['effective_mode'] );
		self::assertSame( 'active', $status['updater_state'] );
		self::assertSame( 'neutral_target_unavailable', $status['updater_code'] );
		self::assertArrayNotHasKey( 'next_check', $status );
		self::assertNull( $status['offered_version'] );
		self::assertSame( 1_700_000_000, $status['last_check'] );
	}

	public function test_updater_diagnostics_failure_is_contained(): void {
		$status = self::diagnostics_for( self::native_target( new RuntimeException( 'sensitive failure' ), false ) );

		self::assertSame( 'inactive', $status['updater_state'] );
		self::assertSame( 'diagnostics_unavailable', $status['updater_code'] );
	}

	public function test_disabled_policy_without_target_reports_native_discovery_disabled(): void {
		$status = self::diagnostics_for( null );

		self::assertSame( 'disabled', $status['effective_mode'] );
		self::assertSame( 'inactive', $status['updater_state'] );
		self::assertSame( 'native_discovery_disabled', $status['updater_code'] );
	}

	public function test_policy_is_refreshed_per_operation_with_one_snapshot_per_diagnostics(): void {
		self::with_temp_dir(
			static function ( string $directory ): void {
				$disabled = CoreSelfUpdatePolicy::detect( $directory . '/ran-booster.php', '1.2.3' );
				$marker   = wp_json_encode(
					array(
						'schema'         => 'ran-booster-core-release',
						'schema_version' => 1,
						'version'        => '1.2.3',
						'commit'         => str_repeat( 'a', 40 ),
					),
					JSON_THROW_ON_ERROR
				);
				self::assertIsString( $marker );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Disposable release provenance fixture.
				self::assertNotFalse( file_put_contents( $directory . '/ran-booster-release.json', $marker ) );
				$enabled = CoreSelfUpdatePolicy::detect( $directory . '/ran-booster.php', '1.2.3' );
				$policy  = $disabled;
				$calls   = 0;
				$target  = self::native_target( new RepositoryReleaseNativeTargetStatus( true ) );
				$check   = new CoreSelfUpdateCheck( $target, static fn (): bool => true, 'ran-booster/ran-booster.php', 'stable' );
				$status  = new CoreSelfUpdateStatus(
					static function () use ( &$policy, &$calls ): CoreSelfUpdatePolicy {
						++$calls;
						return $policy;
					},
					$target,
					$check,
					static fn (): string => '1.2.5'
				);

				self::assertFalse( $status->can_check() );
				self::assertNull( $status->diagnostics()['offered_version'] );
				self::assertSame( 2, $calls );
				$policy = $enabled;
				self::assertTrue( $status->can_check() );
				$diagnostics = $status->diagnostics();
				self::assertSame( 'enabled', $diagnostics['effective_mode'] );
				self::assertNull( $diagnostics['updater_code'] );
				self::assertSame( '1.2.5', $diagnostics['offered_version'] );
				self::assertSame( 4, $calls );
				$policy = $disabled;
				self::assertFalse( $status->can_check() );
				self::assertSame( 'disabled', $status->diagnostics()['effective_mode'] );
			}
		);
	}

	public function test_normalizes_the_neutral_native_target_status(): void {
		$status = self::diagnostics_for( self::native_target( new RepositoryReleaseNativeTargetStatus( true, '1.2.4', 'newer' ) ) );

		self::assertSame( 'active', $status['updater_state'] );
		self::assertNull( $status['updater_code'] );
		self::assertNull( $status['offered_version'] );
		self::assertNull( $status['last_check'] );
	}

	/** @return array<string, int|string|null> */
	private static function diagnostics_for( ?RepositoryReleaseNativeTarget $target ): array {
		$diagnostics = array();
		self::with_temp_dir(
			static function ( string $directory ) use ( $target, &$diagnostics ): void {
				$policy      = CoreSelfUpdatePolicy::detect( $directory . '/ran-booster.php', '1.2.3' );
				$diagnostics = ( new CoreSelfUpdateStatus( static fn (): CoreSelfUpdatePolicy => $policy, $target ) )->diagnostics();
			}
		);
		return $diagnostics;
	}

	/** @param callable(string):void $callback */
	private static function with_temp_dir( callable $callback ): void {
		$directory = sys_get_temp_dir() . '/ran-booster-self-update-status-' . bin2hex( random_bytes( 6 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Disposable focused fixture setup.
		self::assertTrue( mkdir( $directory, 0700 ) );
		$clean = true;
		try {
			$callback( $directory );
		} finally {
			$marker = $directory . '/ran-booster-release.json';
			if ( is_file( $marker ) && ! is_link( $marker ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Disposable fixture cleanup.
				$clean = unlink( $marker );
			}
			if ( is_dir( $directory ) && ! is_link( $directory ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Disposable focused fixture cleanup.
				$clean = rmdir( $directory ) && $clean;
			}
		}
		self::assertTrue( $clean );
	}

	private static function native_target(
		RepositoryReleaseNativeTargetStatus|Throwable $outcome,
		bool $refresh = true
	): RepositoryReleaseNativeTarget {
		return new class( $outcome, $refresh ) implements RepositoryReleaseNativeTarget {
			public function __construct(
				private readonly RepositoryReleaseNativeTargetStatus|Throwable $outcome,
				private readonly bool $refresh
			) {}

			public function matches_check_source( string $runtime_provider, string $repository_identity, string $channel ): bool {
				unset( $runtime_provider, $repository_identity, $channel );
				return false;
			}

			public function register(): bool {
				return true;
			}

			public function status(): RepositoryReleaseNativeTargetStatus {
				if ( $this->outcome instanceof Throwable ) {
					throw $this->outcome;
				}
				return $this->outcome;
			}

			public function refresh(): bool {
				return $this->refresh;
			}
		};
	}
}
