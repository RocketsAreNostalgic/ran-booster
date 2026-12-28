<?php
/**
 * Runtime integration tests for WordPress update-call announcement deferral, nested transient saves, last-check reads, and skip-thinning heartbeats.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\WordPress;

use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use RAN\Activity\ActivityRequest;
use RAN\Activity\ActivityStore;
use RAN\AdoptionIdentity;
use RAN\Deployment\DeploymentPolicy;
use RAN\Deployment\RepositoryBranchCheckEvidenceStore;
use RAN\Package;
use RAN\PackageSource;
use RAN\RepositoryProvider\RepositoryReference;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\Tests\Activity\InMemoryActivityConnection;
use RAN\WordPress\ManagedReleaseConfiguration;
use RAN\WordPress\ManagedReleaseTargetRegistrar;

/** Verifies WordPress update-call announcement deferral, nested/unwound isolation, last-check reads, and skip-thinning heartbeats. */
final class ManagedReleaseUpdateCallAnnouncementTest extends ManagedReleaseRuntimeTestCase {

	#[After]
	protected function reset_activity_globals(): void {
		unset( $GLOBALS['ran_booster_activity_options'], $GLOBALS['ran_booster_storage_test_options'], $GLOBALS['ran_booster_activity_listeners'], $GLOBALS['ran_booster_activity_fired'] );
		ActivityStore::announce_held();
	}

	/** Emits the updater's start and completion actions for one check. */
	private function emit_check( ManagedReleaseTargetRegistrar $registrar, string $status, string $reason, bool $rate_limited = false ): void {
		static $sequence = 0;
		$check_id        = str_pad( dechex( ++$sequence ), 32, '0', STR_PAD_LEFT );
		$registrar->activity_check_started(
			array(
				'check_id'            => $check_id,
				'network_id'          => 1,
				'blog_id'             => 1,
				'target_type'         => 'plugin',
				'installed_identity'  => self::NATIVE_PLUGIN,
				'provider_code'       => 'github',
				'repository_identity' => '123456789',
				'channel'             => 'stable',
				'binding_hash'        => str_repeat( 'b', 64 ),
			)
		);
		$registrar->activity_check_completed(
			array(
				'check_id'                  => $check_id,
				'status'                    => $status,
				'reason'                    => $reason,
				'relationship'              => null,
				'installed_version'         => null,
				'candidate_version'         => null,
				'offered_version'           => null,
				'candidate_validation_code' => null,
				'rejections'                => array(),
				'fault'                     => $rate_limited ? array(
					'reason'      => 'rate_limited',
					'retry_after' => null,
					'http_status' => 429,
				) : null,
			)
		);
	}

	/** @return list<string> status:reason of every stored row, oldest first. */
	private function recorded( InMemoryActivityConnection $connection ): array {
		return array_map( static fn ( array $row ): string => $row['status'] . ':' . $row['reason'], $connection->rows );
	}

	private function latest_check_row( ActivityStore $activity, Package $package ): string {
		$context = ( new RepositoryBranchCheckEvidenceStore() )->activity_context( 'plugin', $package, 'release.check' );
		self::assertNotNull( $context['adoption_token'] );
		$latest = $activity->summary( 'plugin', $context['subject_identity'], $context['adoption_token'], $context['context'], 'release.check' )['latest'];

		return null === $latest ? 'none' : $latest['status'] . ':' . $latest['reason'];
	}

	/**
	 * Resets this separate process between update-call phases: queued package calls, transient/hook state,
	 * pending Activity holds, and a listener recording each announcement's reason, stored row count, and saves made by then.
	 *
	 * @param list<list<\Closure(): mixed>> $calls
	 * @return \ArrayObject<int, array{string, int, list<string>}>
	 */
	private function update_call_world( bool $throwing = true, array $calls = array() ): \ArrayObject {
		unset( $GLOBALS['ran_booster_activity_listeners'], $GLOBALS['ran_booster_activity_fired'] );
		unset( $GLOBALS['ran_booster_checked'], $GLOBALS['ran_booster_transients'], $GLOBALS['ran_booster_saves'], $GLOBALS['ran_booster_read_filters'], $GLOBALS['ran_booster_pre_set_filters'], $GLOBALS['ran_booster_post_set_actions'] );
		$GLOBALS['ran_booster_runtime_actions'] = array();
		$GLOBALS['ran_booster_update_calls']    = $calls;
		ActivityStore::announce_after( static fn (): null => null );
		[$registrar, , $connection] = $this->recording_world();
		/** @var \ArrayObject<int, array{string, int, list<string>}> $heard */
		$heard = new \ArrayObject();
		$GLOBALS['ran_booster_activity_listeners']['ran_booster_activity_recorded'] = static function ( array $record ) use ( $heard, $connection, $throwing ): void {
			$heard->append( array( $record['reason'], count( $connection->rows ), $GLOBALS['ran_booster_saves'] ?? array() ) );
			if ( $throwing ) {
				throw new \RuntimeException( 'listener ' . count( $heard ) );
			}
		};
		$GLOBALS['ran_booster_check'] = fn ( string $reason ) => $this->emit_check( $registrar, 'release_list_failed' === $reason ? 'failed' : 'succeeded', $reason );

		return $heard;
	}

	/**
	 * One package's check, as the update call's hostname filter runs it.
	 *
	 * @return \Closure(): null
	 */
	private static function check( string $reason ): \Closure {
		return static function () use ( $reason ): null {
			$GLOBALS['ran_booster_check']( $reason );
			return null;
		};
	}

	/** @return list<\Closure(): null> */
	private static function checks( string ...$reasons ): array {
		return array_values( array_map( static fn ( string $reason ): \Closure => self::check( $reason ), $reasons ) );
	}

	/** Starts WordPress's update call for the transient, which takes the next queued package list. */
	private static function update( string $transient ): \Closure {
		return static fn () => 'update_plugins' === $transient ? wp_update_plugins() : wp_update_themes();
	}

	/** Runs an operation whose announcement listener throws, as WordPress lets it propagate. */
	private static function listener_throws( \Closure $run, string $expected = 'listener 1' ): void {
		try {
			$run();
			self::fail( 'The listener exception must propagate.' );
		} catch ( \RuntimeException $exception ) {
			self::assertSame( $expected, $exception->getMessage() );
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_word_press_update_calls_defer_announcements_across_final_nested_and_unwound_saves(): void {
		// Clean-slate preflight: global wp_update_*() doubles must not exist in this isolated subprocess before loading them.
		self::assertFalse( function_exists( 'wp_update_plugins' ) );
		self::assertFalse( function_exists( 'wp_update_themes' ) );
		require_once __DIR__ . '/UpdateCallWordPressFunctions.php';

		// Phase 1: Standard, unchanged-preliminary, nested-trigger, pre-save, and post-save final announcements.
		$this->assert_final_save_announcements();

		// Phase 2: Nested update calls, nested transient writes, and interleaved announce_after() work never release early.
		$this->assert_nested_saves_and_interleaved_work();

		// Phase 3: Unwound calls release on the next announcement; unchanged final saves release at shutdown last (flips ActivityStore::$finishing).
		$this->assert_unwound_and_unchanged_releases();
	}

	private function assert_final_save_announcements(): void {
		$two_checks = self::checks( 'no_newer_candidate', 'update_available' );

		foreach ( array( 'update_plugins', 'update_themes' ) as $transient ) {
			$saves           = array( "{$transient}=preliminary", "{$transient}=checked" );
			$unchanged_saves = array( "{$transient}=preliminary unchanged", "{$transient}=checked" );

			// 1. Standard update call announces only after every package ran and its own final save wrote; remaining listeners stay queued.
			$heard = $this->update_call_world( true, array( self::checks( 'no_newer_candidate', 'release_list_failed', 'update_available' ) ) );
			self::listener_throws( self::update( $transient ) );
			self::assertSame( array( array( 'no_newer_candidate', 3, $saves ) ), $heard->getArrayCopy() );
			self::listener_throws( static fn (): null => ActivityStore::announce_after( static fn (): null => null ), 'listener 2' );
			self::assertSame( array( 'no_newer_candidate', 'release_list_failed' ), array_column( $heard->getArrayCopy(), 0 ) );

			// 2. Changed final save still announces when WordPress skipped an unchanged preliminary write.
			$heard = $this->update_call_world( false, array( $two_checks ) );
			$GLOBALS['ran_booster_transients'][ $transient ] = 'preliminary';
			self::update( $transient )();
			self::assertSame( $unchanged_saves, $GLOBALS['ran_booster_saves'] );
			self::assertSame( array( 'no_newer_candidate', 'update_available' ), array_column( $heard->getArrayCopy(), 0 ) );

			// 3. Update call started inside another transient's pre-save filter announces before wp_update_*() returns.
			$heard = $this->update_call_world( false, array( $two_checks ) );
			$GLOBALS['ran_booster_transients'][ $transient ] = 'preliminary';
			$returned                                        = array();
			$GLOBALS['ran_booster_pre_set_filters']          = array(
				static function ( string $saving ) use ( $transient, $heard, &$returned ): void {
					if ( 'unrelated' === $saving ) {
						self::update( $transient )();
						$returned = $heard->getArrayCopy();
					}
				},
			);
			set_site_transient( 'unrelated', 'value' );
			self::assertSame( array( array( 'no_newer_candidate', 2, $unchanged_saves ), array( 'update_available', 2, $unchanged_saves ) ), $returned );
			self::assertSame( array_merge( $unchanged_saves, array( 'unrelated=value' ) ), $GLOBALS['ran_booster_saves'] );

			// 4. Outcome stored inside the final pre-save filter announces after that save writes.
			$heard                                  = $this->update_call_world( false, array( array() ) );
			$GLOBALS['ran_booster_pre_set_filters'] = array(
				static function ( string $saving, mixed $value ) use ( $transient ): void {
					if ( $transient === $saving && 'checked' === $value ) {
						$GLOBALS['ran_booster_check']( 'update_available' );
					}
				},
			);
			self::update( $transient )();
			self::assertSame( array( array( 'update_available', 1, $saves ) ), $heard->getArrayCopy() );

			// 5. Outcome held from an earlier unchanged final pre-save filter waits through a second call's preliminary save and announces on its final save.
			$heard                                        = $this->update_call_world( false, array( array(), self::checks( 'update_available' ) ) );
			$GLOBALS['ran_booster_checked'][ $transient ] = 'preliminary';
			$pre_save_calls                               = 0;
			$GLOBALS['ran_booster_pre_set_filters']       = array(
				static function ( string $saving ) use ( $transient, &$pre_save_calls ): void {
					if ( $transient === $saving && 2 === ++$pre_save_calls ) {
						$GLOBALS['ran_booster_check']( 'no_newer_candidate' );
					}
				},
			);
			self::update( $transient )();
			self::assertSame( array(), $heard->getArrayCopy() );
			unset( $GLOBALS['ran_booster_checked'][ $transient ], $GLOBALS['ran_booster_transients'][ $transient ] );
			self::update( $transient )();
			$two_call_saves = array_merge( array( "{$transient}=preliminary", "{$transient}=preliminary unchanged" ), $saves );
			self::assertSame( array( array( 'no_newer_candidate', 2, $two_call_saves ), array( 'update_available', 2, $two_call_saves ) ), $heard->getArrayCopy() );

			// 6. Outcome stored in the generic post-save action announces before the update call returns.
			$heard                                   = $this->update_call_world( false, array( self::checks( 'no_newer_candidate' ) ) );
			$GLOBALS['ran_booster_post_set_actions'] = array(
				static function ( string $saved, mixed $value ) use ( $transient ): void {
					if ( $transient === $saved && 'checked' === $value ) {
						$GLOBALS['ran_booster_check']( 'update_available' );
					}
				},
			);
			self::update( $transient )();
			self::assertSame( array( array( 'no_newer_candidate', 1, $saves ), array( 'update_available', 2, $saves ) ), $heard->getArrayCopy() );

			// 7. Same-type update started from the generic post-save action (and a follow-up check) announces before returning.
			$heard                                   = $this->update_call_world( false, array( self::checks( 'no_newer_candidate' ), self::checks( 'update_available' ) ) );
			$after_nested                            = array();
			$after_post_save                         = array();
			$started                                 = false;
			$GLOBALS['ran_booster_post_set_actions'] = array(
				static function ( string $saved, mixed $value ) use ( $transient, $heard, &$after_nested, &$after_post_save, &$started ): void {
					if ( $transient === $saved && 'checked' === $value && ! $started ) {
						$started = true;
						// Reset the transient so the nested call's preliminary and final saves both write.
						unset( $GLOBALS['ran_booster_transients'][ $transient ] );
						self::update( $transient )();
						$after_nested = $heard->getArrayCopy();
						// An outcome stored after the nested call returns also announces before the outer call returns.
						$GLOBALS['ran_booster_check']( 'no_candidates' );
						$after_post_save = $heard->getArrayCopy();
					}
				},
			);
			self::update( $transient )();
			$nested_saves    = array_merge( $saves, $saves );
			$expected_nested = array( array( 'no_newer_candidate', 1, $saves ), array( 'update_available', 2, $nested_saves ) );
			self::assertSame( $expected_nested, $after_nested );
			self::assertSame( array_merge( $expected_nested, array( array( 'no_candidates', 3, $nested_saves ) ) ), $after_post_save );
		}
	}

	private function assert_nested_saves_and_interleaved_work(): void {
		$three_checks        = self::checks( 'no_newer_candidate', 'release_list_failed', 'update_available' );
		$three_no_candidates = self::checks( 'no_candidates', 'no_candidates', 'no_candidates' );

		foreach ( array(
			'update_plugins' => 'update_themes',
			'update_themes'  => 'update_plugins',
		) as $outer => $inner ) {
			$saves = array( "{$outer}=preliminary", "{$outer}=checked" );

			// 1. Nested other-type call, nested same-type call, and external outer transient write never announce before outer's final save.
			$heard = $this->update_call_world(
				true,
				array(
					array(
						self::check( 'no_newer_candidate' ),
						self::update( $inner ),
						self::update( $outer ),
						static fn () => set_site_transient( $outer, 'other' ),
						self::check( 'no_candidates' ),
					),
					self::checks( 'release_list_failed' ),
					self::checks( 'update_available' ),
				)
			);
			self::listener_throws( self::update( $outer ) );
			self::assertSame( array( array( 'no_newer_candidate', 4, $GLOBALS['ran_booster_saves'] ) ), $heard->getArrayCopy() );
			self::assertSame( "{$outer}=checked", end( $GLOBALS['ran_booster_saves'] ) );

			// 2. Write nested in the final pre-save filter never announces before the outer final save completes.
			$heard                                  = $this->update_call_world( true, array( $three_checks ) );
			$nested                                 = false;
			$GLOBALS['ran_booster_pre_set_filters'] = array(
				static function ( string $saving, mixed $value ) use ( &$nested ): void {
					if ( 'checked' === $value && ! $nested ) {
						$nested = true;
						set_site_transient( $saving, 'nested' );
					}
				},
			);
			self::listener_throws( self::update( $outer ) );
			self::assertSame( array( array( 'no_newer_candidate', 3, array( "{$outer}=preliminary", "{$outer}=nested", "{$outer}=checked" ) ) ), $heard->getArrayCopy() );

			// 3. Same call started from the preliminary save's pre-save filter never lets the outer preliminary save announce.
			$heard                                  = $this->update_call_world( true, array( $three_checks, $three_no_candidates ) );
			$started                                = false;
			$GLOBALS['ran_booster_pre_set_filters'] = array(
				static function ( string $saving, mixed $value ) use ( &$started ): void {
					if ( 'preliminary' === $value && ! $started ) {
						$started = true;
						self::update( $saving )();
					}
				},
			);
			self::listener_throws( self::update( $outer ) );
			self::assertSame( array( array( 'no_candidates', 6, $GLOBALS['ran_booster_saves'] ) ), $heard->getArrayCopy() );
			self::assertSame( "{$outer}=checked", end( $GLOBALS['ran_booster_saves'] ) );

			// 4. Same call started from the initial site_transient_{$outer} read filter never lets the outer preliminary save announce.
			$heard                               = $this->update_call_world( true, array( $three_checks, $three_no_candidates ) );
			$started                             = false;
			$GLOBALS['ran_booster_read_filters'] = array(
				static function ( string $reading ) use ( &$started ): void {
					if ( ! $started ) {
						$started = true;
						self::update( $reading )();
					}
				},
			);
			self::listener_throws( self::update( $outer ) );
			self::assertSame( array( array( 'no_candidates', 6, $GLOBALS['ran_booster_saves'] ) ), $heard->getArrayCopy() );
			self::assertSame( array_merge( $saves, $saves ), $GLOBALS['ran_booster_saves'] );

			// 5. Booster announce_after() work between packages or in pre-save filters never announces the update call early.
			$heard                                  = $this->update_call_world(
				false,
				array(
					array(
						self::check( 'no_newer_candidate' ),
						static fn () => ActivityStore::announce_after( self::check( 'release_list_failed' ) ),
						static fn () => ActivityStore::announce_after( static fn (): null => null ),
						self::check( 'update_available' ),
					),
				)
			);
			$GLOBALS['ran_booster_pre_set_filters'] = array( static fn () => ActivityStore::announce_after( static fn (): null => null ) );
			self::update( $outer )();
			self::assertSame(
				array(
					array( 'no_newer_candidate', 3, $saves ),
					array( 'release_list_failed', 3, $saves ),
					array( 'update_available', 3, $saves ),
				),
				$heard->getArrayCopy()
			);
		}
	}

	private function assert_unwound_and_unchanged_releases(): void {
		// 1. An exception unwinding wp_update_plugins() leaves its hostname filter on wp_current_filter; the next Booster announcement delivers stranded outcomes once.
		$failure = new \LogicException( 'Package filter failed.' );
		$heard   = $this->update_call_world(
			false,
			array(
				array(
					self::check( 'no_newer_candidate' ),
					static function () use ( $failure ): never {
						throw $failure;
					},
				),
			)
		);
		// WordPress pops no hook an exception unwinds, so its hostname filter stays on the current-filter list.
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- This separate process models the hook WordPress leaves behind.
		$GLOBALS['wp_current_filter'][] = 'update_plugins_github.com';
		try {
			wp_update_plugins();
			self::fail( 'The package filter exception must propagate.' );
		} catch ( \LogicException $caught ) {
			self::assertSame( $failure, $caught );
		}
		self::assertSame( array(), $heard->getArrayCopy() );
		ActivityStore::announce_after( self::check( 'update_available' ) );
		self::assertSame( array( 'no_newer_candidate', 'update_available' ), array_column( $heard->getArrayCopy(), 0 ) );
		ActivityStore::announce_held();
		self::assertCount( 2, $heard );
		array_pop( $GLOBALS['wp_current_filter'] );

		// 2. An unchanged final update save fires nothing from WordPress; Booster's shutdown callback delivers held outcomes.
		foreach ( array( 'update_plugins', 'update_themes' ) as $transient ) {
			$heard                                        = $this->update_call_world( false, array( self::checks( 'no_newer_candidate', 'update_available' ) ) );
			$GLOBALS['ran_booster_checked'][ $transient ] = 'preliminary';
			self::update( $transient )();
			self::assertSame( array( "{$transient}=preliminary", "{$transient}=preliminary unchanged" ), $GLOBALS['ran_booster_saves'] );
			self::assertSame( array(), $heard->getArrayCopy() );
			ActivityStore::announce_at_shutdown();
			self::assertSame( array( 'no_newer_candidate', 'update_available' ), array_column( $heard->getArrayCopy(), 0 ) );
		}
	}

	public function test_a_method_named_like_an_update_call_holds_nothing(): void {
		[$registrar] = $this->recording_world();
		$fired       = array();
		$GLOBALS['ran_booster_activity_listeners']['ran_booster_activity_recorded'] = static function ( array $record ) use ( &$fired ): void {
			$fired[] = $record['reason'];
		};
		$wrapper = new class() {
			public function wp_update_plugins( \Closure $check ): void {
				$check();
			}

			public function wp_update_themes( \Closure $check ): void {
				$check();
			}
		};
		// Only WordPress's global functions hold: a check inside a method of the same name announces at once.
		$wrapper->wp_update_plugins( fn () => $this->emit_check( $registrar, 'succeeded', 'no_newer_candidate' ) );
		self::assertSame( array( 'no_newer_candidate' ), $fired );
		$wrapper->wp_update_themes( fn () => $this->emit_check( $registrar, 'succeeded', 'update_available' ) );
		self::assertCount( 2, $fired );
	}

	public function test_last_check_reads_shared_row_validates_timestamps_and_scopes_to_current_revision(): void {
		[$registrar, , $connection] = $this->recording_world();
		self::assertNull( $registrar->last_check( 'plugin', self::NATIVE_PLUGIN ) );

		$this->emit_check( $registrar, 'succeeded', 'no_newer_candidate' );
		$check = $registrar->last_check( 'plugin', self::NATIVE_PLUGIN );
		self::assertIsArray( $check );
		self::assertSame( array( 1, 'succeeded', 'no_newer_candidate' ), array( $check['id'], $check['status'], $check['reason'] ) );
		self::assertSame( strtotime( $connection->rows[0]['started_at'] . ' UTC' ), $check['checked_at'] );

		// A rate-limited check stores the same qualified reason the request observed; a plain failure keeps its own.
		$this->emit_check( $registrar, 'failed', 'release_list_failed', true );
		self::assertSame( 'failed:rate_limited', $this->recorded( $connection )[1] );
		self::assertSame(
			array(
				'status' => 'failed',
				'reason' => 'rate_limited',
			),
			$registrar->check_outcome( 'plugin', self::NATIVE_PLUGIN )
		);
		self::assertSame( array( 2, 'failed', 'rate_limited' ), array_slice( array_values( (array) $registrar->last_check( 'plugin', self::NATIVE_PLUGIN ) ), 0, 3 ) );
		$this->emit_check( $registrar, 'failed', 'release_list_failed' );
		self::assertSame( 'failed:release_list_failed', $this->recorded( $connection )[2] );

		// A later skip leaves the earlier dated result readable; an unreadable store never looks empty.
		$this->emit_check( $registrar, 'skipped', 'discovery_not_admitted' );
		$latest = $registrar->last_check( 'plugin', self::NATIVE_PLUGIN );
		self::assertIsArray( $latest );
		self::assertSame( 3, $latest['id'] );
		$connection->fail_reads = true;
		self::assertFalse( $registrar->last_check( 'plugin', self::NATIVE_PLUGIN ) );

		// Completed timestamp fills in for an empty started_at, while invalid types or malformed times fail closed.
		[$registrar, , $connection] = $this->recording_world();
		$this->emit_check( $registrar, 'succeeded', 'no_newer_candidate' );
		$connection->rows[0]['started_at']   = '';
		$connection->rows[0]['completed_at'] = '2026-11-18 11:06:40';
		$dated                               = $registrar->last_check( 'plugin', self::NATIVE_PLUGIN );
		self::assertIsArray( $dated );
		self::assertSame( 1795000000, $dated['checked_at'] );
		self::assertFalse( $registrar->last_check( 'widget', self::NATIVE_PLUGIN ) );
		foreach ( array( '', '2026-11-18', 'not a time', '2026-11-18 11:06:40 UTC' ) as $time ) {
			$connection->rows[0]['completed_at'] = null;
			$connection->rows[0]['started_at']   = $time;
			self::assertFalse( $registrar->last_check( 'plugin', self::NATIVE_PLUGIN ), $time );
		}

		// Track or settings revisions start a new check context; missing Activity fails closed and branch packages return null.
		[$registrar, $activity] = $this->recording_world();
		$this->emit_check( $registrar, 'succeeded', 'update_available' );
		self::assertIsArray( $registrar->last_check( 'plugin', self::NATIVE_PLUGIN ) );
		$changed     = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::DISABLED, source_revision: 2 );
		[$after]     = $this->native_plugin_registrar( $changed, activity: $activity );
		[$no_record] = $this->native_plugin_registrar( $changed );
		self::assertNull( $after->last_check( 'plugin', self::NATIVE_PLUGIN ) );
		self::assertFalse( $no_record->last_check( 'plugin', self::NATIVE_PLUGIN ) );
		$branch      = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::DISABLED, source: PackageSource::BRANCH );
		[$on_branch] = $this->native_plugin_registrar( $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::DISABLED ), $branch, $activity );
		self::assertNull( $on_branch->last_check( 'plugin', self::NATIVE_PLUGIN ) );
	}

	public function test_background_skip_thinning_heartbeat_isolation_and_established_precedence(): void {
		// 1. Background skips record once per kind inside the heartbeat without leaving incomplete rows.
		[$registrar, , $connection] = $this->recording_world();
		$this->emit_check( $registrar, 'succeeded', 'no_newer_candidate' );
		$this->emit_check( $registrar, 'skipped', 'policy_disabled' );
		$this->emit_check( $registrar, 'skipped', 'policy_disabled' );
		$this->emit_check( $registrar, 'skipped', 'policy_disabled' );
		self::assertSame( array( 'succeeded:no_newer_candidate', 'skipped:policy_disabled' ), $this->recorded( $connection ) );
		$this->emit_check( $registrar, 'skipped', 'policy_forced_off' );
		$this->emit_check( $registrar, 'skipped', 'policy_forced_off' );
		self::assertSame( array( 'succeeded:no_newer_candidate', 'skipped:policy_disabled', 'skipped:policy_forced_off' ), $this->recorded( $connection ) );
		self::assertNotContains( 'incomplete', array_column( $connection->rows, 'status' ) );

		// 2. A repeated skip older than the heartbeat records one more row; just inside the interval still drops.
		[$registrar, , $connection] = $this->recording_world();
		$this->emit_check( $registrar, 'skipped', 'policy_disabled' );
		$connection->rows[0]['started_at'] = gmdate( 'Y-m-d H:i:s', time() - ActivityStore::SKIPPED_HEARTBEAT - 60 );
		$this->emit_check( $registrar, 'skipped', 'policy_disabled' );
		$this->emit_check( $registrar, 'skipped', 'policy_disabled' );
		self::assertSame( array( 'skipped:policy_disabled', 'skipped:policy_disabled' ), $this->recorded( $connection ) );
		$connection->rows[1]['started_at'] = gmdate( 'Y-m-d H:i:s', time() - ActivityStore::SKIPPED_HEARTBEAT + 120 );
		$this->emit_check( $registrar, 'skipped', 'policy_disabled' );
		self::assertCount( 2, $connection->rows, 'Just inside the interval is still a repeat.' );

		// 3. Unreadable history drops background skips fail-closed while still recording real check results.
		[$registrar, , $connection] = $this->recording_world();
		$connection->fail_reads     = true;
		$this->emit_check( $registrar, 'skipped', 'policy_disabled' );
		self::assertSame( array(), $this->recorded( $connection ) );
		$this->emit_check( $registrar, 'failed', 'release_list_failed' );
		self::assertSame( array( 'failed:release_list_failed' ), $this->recorded( $connection ) );

		// 4. Latest recorded check leads with the newest established or failed/rejected result over skips.
		[$registrar, $activity, $connection, $package] = $this->recording_world();
		self::assertSame( 'none', $this->latest_check_row( $activity, $package ) );
		$this->emit_check( $registrar, 'skipped', 'policy_disabled' );
		self::assertSame( 'skipped:policy_disabled', $this->latest_check_row( $activity, $package ), 'With nothing established the skip is shown.' );
		$registrar->mark_manual_check( 'plugin', self::NATIVE_PLUGIN );
		$this->emit_check( $registrar, 'succeeded', 'newer_release_observed' );
		$this->emit_check( $registrar, 'skipped', 'policy_forced_off' );
		self::assertSame( array( 'skipped:policy_disabled', 'succeeded:newer_release_observed', 'skipped:policy_forced_off' ), $this->recorded( $connection ) );
		self::assertSame( 'succeeded:newer_release_observed', $this->latest_check_row( $activity, $package ) );
		$this->emit_check( $registrar, 'rejected', 'candidate_rejected' );
		self::assertSame( 'rejected:candidate_rejected', $this->latest_check_row( $activity, $package ), 'A newer rejected or failed result leads over the older one and over skips.' );

		// 5. Each package context thins its skips independently.
		$connection                              = new InMemoryActivityConnection();
		$store                                   = new ActivityStore( $connection );
		$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
		$kept                                    = array();
		$tokens                                  = array(
			'one/one.php' => AdoptionIdentity::create( 'gh', '123' ),
			'two/two.php' => AdoptionIdentity::create( 'gh', '123' ),
		);
		foreach ( array( 'one/one.php', 'two/two.php', 'one/one.php', 'two/two.php' ) as $identity ) {
			$capture = array(
				'subject_type'     => 'plugin',
				'subject_identity' => $identity,
				'adoption_token'   => $tokens[ $identity ],
				'context'          => 'source/access',
				'purpose'          => 'release.check',
				'provenance'       => 'core',
			);
			$id      = $store->begin( 'gh', new ActivityRequest( 'release.check', new RepositoryReference( 'owner/repository', '123', false, null ), 'plugin', $identity ), $capture );
			self::assertNotNull( $id );
			if ( ! $store->discard_repeated_skip( $id, 'policy_disabled' ) ) {
				$store->complete( $id, 'skipped', 'policy_disabled' );
				$kept[] = $identity;
			}
		}
		self::assertSame( array( 'one/one.php', 'two/two.php' ), $kept );
	}

	public function test_manual_checks_record_every_row_and_bypass_skip_thinning(): void {
		// 1. A manual check records every row and never reads history first.
		[$registrar, , $connection] = $this->recording_world();
		$this->emit_check( $registrar, 'skipped', 'policy_disabled' );
		$registrar->mark_manual_check( 'plugin', self::NATIVE_PLUGIN );
		$connection->fail_reads = true;
		$this->emit_check( $registrar, 'skipped', 'policy_disabled' );
		$this->emit_check( $registrar, 'skipped', 'policy_disabled' );
		self::assertSame( array( 'skipped:policy_disabled', 'skipped:policy_disabled', 'skipped:policy_disabled' ), $this->recorded( $connection ) );

		// 2. Facade manual refresh records after background skips and repeats inside the cooldown.
		[$registrar, $activity, $connection, $package] = $this->recording_world();
		$plugins                                       = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
		$store = new RuntimeReleaseStore( array( "plugin\0" . self::NATIVE_PLUGIN => new ManagedReleaseConfiguration( 'example', 'example.php' ) ) );
		$this->stub_filter(
			'ran_wp_release_updater_check_releases_v1',
			function () use ( $registrar ): array {
				$this->emit_check( $registrar, 'skipped', 'policy_disabled' );

				return array(
					'status'  => 'skipped',
					'reason'  => 'policy_disabled',
					'offered' => false,
				);
			}
		);
		$facade = $this->facade(
			$plugins,
			$this->createStub( ThemeRepository::class ),
			$store,
			$registrar,
			new RuntimeUpdaterLock(),
			$this->release_metadata_registry()
		);
		$this->emit_check( $registrar, 'skipped', 'policy_disabled' );
		self::assertCount( 1, $connection->rows );
		$codes = array(
			$facade->refresh( 'plugin', self::NATIVE_PLUGIN, 1 )->code(),
			$facade->refresh( 'plugin', self::NATIVE_PLUGIN, 1 )->code(),
		);
		self::assertSame( array( 'refresh_skipped_disabled', 'refresh_skipped_disabled' ), $codes );
		self::assertCount( 3, $connection->rows, 'Both manual checks that ran are recorded next to the earlier background skip.' );
		self::assertSame( 'skipped:policy_disabled', $this->latest_check_row( $activity, $package ) );
	}
}
