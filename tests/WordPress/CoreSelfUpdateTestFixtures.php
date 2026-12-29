<?php
/**
 * Shared static fixtures for CoreSelfUpdateCheck and CoreSelfUpdateProjectionComposition tests.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\WordPress;

use PHPUnit\Framework\Assert;
use RAN\RepositoryProvider\RepositoryReleaseNativeTarget;
use RAN\RepositoryProvider\RepositoryReleaseNativeTargetStatus;
use RAN\Storage\AtomicStorage;
use RAN\WordPress\CoreSelfUpdateCheck;

/** Provides CAS wpdb doubles, native target stubs, and check-event dispatchers for Core self-update tests. */
final class CoreSelfUpdateTestFixtures {

	/** @return object{options: string, last_error: string} */
	public static function cas_wpdb(): object {
		return new class() {
			public string $options    = 'wp_options';
			public string $last_error = '';
			/** @return array{0: string, 1: array<int|string, mixed>} */
			public function prepare( string $query, mixed ...$arguments ): array {
				return array( $query, $arguments );
			}
			/** @param array{0: string, 1: array<int|string, mixed>} $prepared */
			public function query( array $prepared ): int {
				[ $query, $args ]             = $prepared;
				$is_insert                    = str_starts_with( $query, 'INSERT' );
				[ $table, $name, $new, $old ] = $is_insert ? array( $args[0], $args[1], $args[2], null ) : array( $args[0], $args[2], $args[1], $args[3] );
				if ( ( $GLOBALS['ran_booster_core_check_write_fails'] ?? false ) || $this->options !== $table ) {
					return 0;
				}
				$current = $GLOBALS['ran_booster_core_check_options'][ $name ] ?? null;
				if ( $is_insert ? null !== $current : $current !== $old ) {
					return 0;
				}
				$GLOBALS['ran_booster_core_check_options'][ $name ] = $new;
				return 1;
			}
		};
	}

	public static function reset_check_state(): void {
		$GLOBALS['ran_booster_core_check_options']     = array();
		$GLOBALS['ran_booster_core_check_actions']     = array();
		$GLOBALS['ran_booster_core_check_write_fails'] = false;
	}

	/** @param array<string, mixed> $state */
	public static function seed_option( array $state ): void {
		unset( $GLOBALS['ran_booster_core_check_options'][ CoreSelfUpdateCheck::OPTION_NAME ] );
		Assert::assertTrue( AtomicStorage::compare_and_swap_option( CoreSelfUpdateCheck::OPTION_NAME, null, $state ) );
	}

	/** @return RepositoryReleaseNativeTarget&object{refreshes: int} */
	public static function target( ?int $last_check = null ): RepositoryReleaseNativeTarget {
		return new class( $last_check ) implements RepositoryReleaseNativeTarget {
			public int $refreshes = 0;
			public function __construct( private readonly ?int $last_check ) {}
			public function matches_check_source( string $runtime_provider, string $repository_identity, string $channel ): bool {
				unset( $runtime_provider, $repository_identity, $channel );
				return false;
			}
			public function register(): bool {
				return true;
			}
			public function status(): RepositoryReleaseNativeTargetStatus {
				return null === $this->last_check ? new RepositoryReleaseNativeTargetStatus( true ) : new RepositoryReleaseNativeTargetStatus( true, '1.0.0-beta.42', 'newer', $this->last_check );
			}
			public function refresh(): bool {
				++$this->refreshes;
				return true;
			}
		};
	}

	/** @return array<string, string> */
	public static function start_event( string $check = 'a', string $type = 'plugin', string $repository = '1319710173', string $plugin = 'ran-booster/ran-booster.php' ): array {
		return array(
			'check_id'            => str_repeat( $check, 32 ),
			'target_type'         => $type,
			'provider_code'       => 'github',
			'repository_identity' => $repository,
			'installed_identity'  => $plugin,
			'channel'             => 'stable',
		);
	}

	/**
	 * @param array<string, mixed> $overrides
	 * @return array<string, mixed>
	 */
	public static function completion_event( string $check = 'a', string $status = 'succeeded', string $reason = 'no_candidates', array $overrides = array() ): array {
		return array_replace(
			array(
				'check_id' => str_repeat( $check, 32 ),
				'status'   => $status,
				'reason'   => $reason,
			),
			$overrides
		);
	}

	/**
	 * @param list<array<string, mixed>> $starts
	 * @param list<array<string, mixed>> $completions
	 */
	public static function dispatch_events( array $starts, array $completions = array() ): void {
		foreach ( array(
			'ran_wp_release_updater_check_started_v1'   => $starts,
			'ran_wp_release_updater_check_completed_v1' => $completions,
		) as $hook => $payloads ) {
			foreach ( $payloads as $payload ) {
				foreach ( $GLOBALS['ran_booster_core_check_actions'][ $hook ] ?? array() as $callback ) {
					$callback( $payload );
				}
			}
		}
	}
}
