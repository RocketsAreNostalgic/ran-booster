<?php
/** Exercises passive Core self-update status normalization and failure containment. */

declare(strict_types=1);

namespace RAN\Tests\Troubleshooting;

use PHPUnit\Framework\Attributes\{CoversClass, TestWith};
use PHPUnit\Framework\TestCase;
use RAN\RepositoryProvider\{RepositoryReleaseNativeTarget, RepositoryReleaseNativeTargetStatus};
use RAN\Tests\Support\TempDirectoryTrait;
use RAN\Troubleshooting\CoreSelfUpdateStatus;
use RAN\WordPress\{CoreSelfUpdateCheck, CoreSelfUpdatePolicy};
use RuntimeException;
use Throwable;

/** Pins CoreSelfUpdateStatus passive diagnostics, failure containment, and policy refresh. */
#[CoversClass( CoreSelfUpdateStatus::class )]
final class CoreSelfUpdateStatusTest extends TestCase {
	use TempDirectoryTrait;

	#[TestWith( array( 'bounded', 'active', 'neutral_target_unavailable', 1_700_000_000 ), 'bounded passive target state' )]
	#[TestWith( array( 'throwing', 'inactive', 'diagnostics_unavailable', null ), 'contained updater diagnostics failure' )]
	#[TestWith( array( 'missing', 'inactive', 'native_discovery_disabled', null ), 'disabled policy without target' )]
	#[TestWith( array( 'neutral', 'active', null, null ), 'normalized neutral target status' )]
	public function test_passive_diagnostics_normalization_and_failure_containment( string $mode, string $expected_state, ?string $expected_code, ?int $expected_last_check ): void {
		$target = match ( $mode ) {
			'bounded'  => self::native_target( new RepositoryReleaseNativeTargetStatus( true, '1.2.4', 'newer', 1_700_000_000, 'neutral_target_unavailable' ) ),
			'throwing' => self::native_target( new RuntimeException( 'sensitive failure' ), false ),
			'neutral'  => self::native_target( new RepositoryReleaseNativeTargetStatus( true, '1.2.4', 'newer' ) ),
			default    => null,
		};
		$policy = CoreSelfUpdatePolicy::detect( $this->make_temp_dir( 'ran-booster-self-update-status-' ) . '/ran-booster.php', '1.2.3' );
		$status = ( new CoreSelfUpdateStatus( static fn (): CoreSelfUpdatePolicy => $policy, $target ) )->diagnostics();

		TroubleshootingTestFixtures::assert_assoc( $status, effective_mode: 'disabled', updater_state: $expected_state, updater_code: $expected_code, offered_version: null, last_check: $expected_last_check );
		self::assertArrayNotHasKey( 'next_check', $status );
	}

	public function test_policy_is_refreshed_per_operation_with_one_snapshot_per_diagnostics(): void {
		$directory = $this->make_temp_dir( 'ran-booster-self-update-status-' );
		$disabled  = CoreSelfUpdatePolicy::detect( $directory . '/ran-booster.php', '1.2.3' );
		$marker    = wp_json_encode( TroubleshootingTestFixtures::assoc( schema: 'ran-booster-core-release', schema_version: 1, version: '1.2.3', commit: str_repeat( 'a', 40 ) ), JSON_THROW_ON_ERROR );
		self::assertIsString( $marker );
		TroubleshootingTestFixtures::write_file( $directory . '/ran-booster-release.json', $marker );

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
		TroubleshootingTestFixtures::assert_assoc( $status->diagnostics(), effective_mode: 'enabled', updater_code: null, offered_version: '1.2.5' );
		self::assertSame( 4, $calls );

		$policy = $disabled;
		self::assertFalse( $status->can_check() );
		self::assertSame( 'disabled', $status->diagnostics()['effective_mode'] );
	}

	private static function native_target( RepositoryReleaseNativeTargetStatus|Throwable $outcome, bool $refresh = true ): RepositoryReleaseNativeTarget {
		return new class( $outcome, $refresh ) implements RepositoryReleaseNativeTarget {
			public function __construct( private readonly RepositoryReleaseNativeTargetStatus|Throwable $outcome, private readonly bool $refresh ) {}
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
