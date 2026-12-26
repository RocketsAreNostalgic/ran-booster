<?php
/**
 * Runtime integration tests for WordPress update-call announcement deferral, nested transient saves, last-check reads, and skip-thinning heartbeats.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\WordPress;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use RAN\Deployment\DeploymentPolicy;
use RAN\Package;
use RAN\PackageSource;
use RAN\RepositoryProvider\RepositoryReference;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\WordPress\ManagedReleaseConfiguration;
use RAN\WordPress\ManagedReleaseTargetRegistrar;

final class ManagedReleaseUpdateCallAnnouncementTest extends ManagedReleaseRuntimeTestCase {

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
	private function recorded( \RAN\Tests\Activity\InMemoryActivityConnection $connection ): array {
		return array_map( static fn ( array $row ): string => $row['status'] . ':' . $row['reason'], $connection->rows );
	}

	private function latest_check_row( \RAN\Activity\ActivityStore $activity, Package $package ): string {
		$context = ( new \RAN\Deployment\RepositoryBranchCheckEvidenceStore() )->activity_context( 'plugin', $package, 'release.check' );
		self::assertNotNull( $context['adoption_token'] );
		$latest = $activity->summary( 'plugin', $context['subject_identity'], $context['adoption_token'], $context['context'], 'release.check' )['latest'];

		return null === $latest ? 'none' : $latest['status'] . ':' . $latest['reason'];
	}

	/**
	 * Prepares this separate process for WordPress's update calls: global doubles of wp_update_plugins(),
	 * wp_update_themes() and set_site_transient(), and a listener recording each announcement's reason, the
	 * rows stored and the saves made by then. Checks run through check().
	 *
	 * @return \ArrayObject<int, array{string, int, list<string>}>
	 */
	private function update_call_world( bool $throwing = true ): \ArrayObject {
		require_once __DIR__ . '/UpdateCallWordPressFunctions.php';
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

	/** Starts WordPress's update call for the transient, which takes the next queued package list. */
	private static function update( string $transient ): \Closure {
		return static fn () => 'update_plugins' === $transient ? wp_update_plugins() : wp_update_themes();
	}

	/** Runs an update call whose first announcement's listener throws, as WordPress lets it propagate. */
	private static function first_listener_throws( \Closure $run ): void {
		try {
			$run();
			self::fail( 'The listener exception must propagate.' );
		} catch ( \RuntimeException $exception ) {
			self::assertSame( 'listener 1', $exception->getMessage() );
		}
	}

	/** @return iterable<string, array{string}> */
	public static function update_calls(): iterable {
		yield 'plugins' => array( 'update_plugins' );
		yield 'themes' => array( 'update_themes' );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	#[DataProvider( 'update_calls' )]
	public function test_word_press_update_call_announces_its_checks_only_once_its_own_save_is_written( string $transient ): void {
		$heard                               = $this->update_call_world();
		$GLOBALS['ran_booster_update_calls'] = array( array( self::check( 'no_newer_candidate' ), self::check( 'release_list_failed' ), self::check( 'update_available' ) ) );
		self::first_listener_throws( self::update( $transient ) );

		// The first listener ran once every package was checked and the call's own second save was written.
		self::assertSame( array( array( 'no_newer_candidate', 3, array( "{$transient}=preliminary", "{$transient}=checked" ) ) ), $heard->getArrayCopy() );
		// The rest stay queued until Booster next announces.
		try {
			\RAN\Activity\ActivityStore::announce_after( static fn (): null => null );
		} catch ( \RuntimeException $exception ) {
			self::assertSame( 'listener 2', $exception->getMessage() );
		}
		self::assertSame( array( 'no_newer_candidate', 'release_list_failed' ), array_column( $heard->getArrayCopy(), 0 ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	#[DataProvider( 'update_calls' )]
	public function test_a_changed_final_save_announces_even_when_the_preliminary_save_was_unchanged( string $transient ): void {
		$heard = $this->update_call_world( false );
		// WordPress skips the preliminary write when last_checked already holds the current second.
		$GLOBALS['ran_booster_transients'][ $transient ] = 'preliminary';
		$GLOBALS['ran_booster_update_calls']             = array( array( self::check( 'no_newer_candidate' ), self::check( 'update_available' ) ) );
		self::update( $transient )();

		// Both checks were announced before the call returned.
		self::assertSame( array( "{$transient}=preliminary unchanged", "{$transient}=checked" ), $GLOBALS['ran_booster_saves'] );
		self::assertSame( array( 'no_newer_candidate', 'update_available' ), array_column( $heard->getArrayCopy(), 0 ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	#[DataProvider( 'update_calls' )]
	public function test_an_update_call_started_from_another_transient_save_announces_before_it_returns( string $transient ): void {
		$heard = $this->update_call_world( false );
		$GLOBALS['ran_booster_transients'][ $transient ] = 'preliminary';
		$GLOBALS['ran_booster_update_calls']             = array( array( self::check( 'no_newer_candidate' ), self::check( 'update_available' ) ) );
		/** @var \ArrayObject<int, array{string, int, list<string>}> $returned */
		$returned = new \ArrayObject();
		// A pre-save callback for an unrelated transient starts WordPress's update call.
		$GLOBALS['ran_booster_pre_set_filters'] = array(
			static function ( string $saving ) use ( $transient, $heard, $returned ): void {
				if ( 'unrelated' === $saving ) {
					self::update( $transient )();
					$returned->exchangeArray( $heard->getArrayCopy() );
				}
			},
		);
		set_site_transient( 'unrelated', 'value' );

		// Both checks were announced after the call's changed final save and before wp_update_*() returned.
		$saves = array( "{$transient}=preliminary unchanged", "{$transient}=checked" );
		self::assertSame(
			array(
				array( 'no_newer_candidate', 2, $saves ),
				array( 'update_available', 2, $saves ),
			),
			$returned->getArrayCopy()
		);
		self::assertSame( array_merge( $saves, array( 'unrelated=value' ) ), $GLOBALS['ran_booster_saves'] );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	#[DataProvider( 'update_calls' )]
	public function test_an_outcome_stored_in_the_final_pre_save_filter_announces_after_that_save( string $transient ): void {
		$heard                                  = $this->update_call_world( false );
		$GLOBALS['ran_booster_update_calls']    = array( array() );
		$GLOBALS['ran_booster_pre_set_filters'] = array(
			static function ( string $saving, mixed $value ) use ( $transient ): void {
				if ( $transient === $saving && 'checked' === $value ) {
					$GLOBALS['ran_booster_check']( 'update_available' );
				}
			},
		);
		self::update( $transient )();

		$saves = array( "{$transient}=preliminary", "{$transient}=checked" );
		self::assertSame( array( array( 'update_available', 1, $saves ) ), $heard->getArrayCopy() );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	#[DataProvider( 'update_calls' )]
	public function test_a_second_update_call_announces_an_outcome_held_from_an_earlier_unchanged_final_pre_save_filter( string $transient ): void {
		$heard                                        = $this->update_call_world( false );
		$GLOBALS['ran_booster_checked'][ $transient ] = 'preliminary';
		$GLOBALS['ran_booster_update_calls']          = array( array(), array( self::check( 'update_available' ) ) );
		$pre_save_calls                               = 0;
		$GLOBALS['ran_booster_pre_set_filters']       = array(
			static function ( string $saving ) use ( $transient, &$pre_save_calls ): void {
				if ( $transient === $saving && 2 === ++$pre_save_calls ) {
					$GLOBALS['ran_booster_check']( 'no_newer_candidate' );
				}
			},
		);
		// Check 1 holds an outcome from its final pre-save filter and skips the unchanged write.
		self::update( $transient )();
		self::assertSame( array(), $heard->getArrayCopy() );

		// Check 2 writes changed data; its preliminary save does not release early, and its final save announces both.
		unset( $GLOBALS['ran_booster_checked'][ $transient ], $GLOBALS['ran_booster_transients'][ $transient ] );
		self::update( $transient )();

		$saves = array( "{$transient}=preliminary", "{$transient}=preliminary unchanged", "{$transient}=preliminary", "{$transient}=checked" );
		self::assertSame(
			array(
				array( 'no_newer_candidate', 2, $saves ),
				array( 'update_available', 2, $saves ),
			),
			$heard->getArrayCopy()
		);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	#[DataProvider( 'update_calls' )]
	public function test_a_generic_post_save_action_outcome_announces_before_the_update_call_returns( string $transient ): void {
		$heard                                   = $this->update_call_world( false );
		$GLOBALS['ran_booster_update_calls']     = array( array( self::check( 'no_newer_candidate' ) ) );
		$GLOBALS['ran_booster_post_set_actions'] = array(
			static function ( string $saved, mixed $value ) use ( $transient ): void {
				if ( $transient === $saved && 'checked' === $value ) {
					$GLOBALS['ran_booster_check']( 'update_available' );
				}
			},
		);
		self::update( $transient )();

		$saves = array( "{$transient}=preliminary", "{$transient}=checked" );
		self::assertSame(
			array(
				array( 'no_newer_candidate', 1, $saves ),
				array( 'update_available', 2, $saves ),
			),
			$heard->getArrayCopy()
		);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	#[DataProvider( 'update_calls' )]
	public function test_a_same_type_update_started_from_the_generic_post_save_action_announces_before_returning( string $transient ): void {
		$heard                               = $this->update_call_world( false );
		$GLOBALS['ran_booster_update_calls'] = array(
			array( self::check( 'no_newer_candidate' ) ),
			array( self::check( 'update_available' ) ),
		);
		/** @var \ArrayObject<int, array{string, int, list<string>}> $after_nested */
		$after_nested = new \ArrayObject();
		/** @var \ArrayObject<int, array{string, int, list<string>}> $after_post_save */
		$after_post_save                         = new \ArrayObject();
		$started                                 = false;
		$GLOBALS['ran_booster_post_set_actions'] = array(
			static function ( string $saved, mixed $value ) use ( $transient, $heard, $after_nested, $after_post_save, &$started ): void {
				if ( $transient === $saved && 'checked' === $value && ! $started ) {
					$started = true;
					// Reset the transient so the nested call's preliminary and final saves both write.
					unset( $GLOBALS['ran_booster_transients'][ $transient ] );
					self::update( $transient )();
					$after_nested->exchangeArray( $heard->getArrayCopy() );
					// An outcome stored after the nested call returns also announces before the outer call returns.
					$GLOBALS['ran_booster_check']( 'no_candidates' );
					$after_post_save->exchangeArray( $heard->getArrayCopy() );
				}
			},
		);
		self::update( $transient )();

		$outer_saves  = array( "{$transient}=preliminary", "{$transient}=checked" );
		$nested_saves = array_merge( $outer_saves, $outer_saves );
		self::assertSame(
			array(
				array( 'no_newer_candidate', 1, $outer_saves ),
				array( 'update_available', 2, $nested_saves ),
			),
			$after_nested->getArrayCopy()
		);
		self::assertSame(
			array(
				array( 'no_newer_candidate', 1, $outer_saves ),
				array( 'update_available', 2, $nested_saves ),
				array( 'no_candidates', 3, $nested_saves ),
			),
			$after_post_save->getArrayCopy()
		);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	#[DataProvider( 'update_calls' )]
	public function test_an_unchanged_update_save_announces_at_the_next_announcement_or_the_request_end( string $transient ): void {
		$heard                                        = $this->update_call_world( false );
		$GLOBALS['ran_booster_checked'][ $transient ] = 'preliminary';
		$GLOBALS['ran_booster_update_calls']          = array( array( self::check( 'no_newer_candidate' ), self::check( 'update_available' ) ) );
		self::update( $transient )();

		// WordPress decided after every filter that the value needs no write, and fired nothing.
		self::assertSame( array( "{$transient}=preliminary", "{$transient}=preliminary unchanged" ), $GLOBALS['ran_booster_saves'] );
		self::assertSame( array(), $heard->getArrayCopy() );
		// Booster's last shutdown callback delivers them, as the next Booster announcement would.
		\RAN\Activity\ActivityStore::announce_at_shutdown();
		self::assertSame( array( 'no_newer_candidate', 'update_available' ), array_column( $heard->getArrayCopy(), 0 ) );
	}

	/** @return iterable<string, array{string, string}> */
	public static function nested_update_calls(): iterable {
		yield 'a theme check started inside the plugin check' => array( 'update_plugins', 'update_themes' );
		yield 'a plugin check started inside the theme check' => array( 'update_themes', 'update_plugins' );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	#[DataProvider( 'nested_update_calls' )]
	public function test_saves_inside_an_update_call_never_announce_it_before_its_own_save( string $outer, string $inner ): void {
		$heard                               = $this->update_call_world();
		$GLOBALS['ran_booster_update_calls'] = array(
			array(
				self::check( 'no_newer_candidate' ),
				// A package's filter starts the other call, then the same call again.
				self::update( $inner ),
				self::update( $outer ),
				// Another hook saves the outer transient.
				static fn () => set_site_transient( $outer, 'other' ),
				self::check( 'no_candidates' ),
			),
			array( self::check( 'release_list_failed' ) ),
			array( self::check( 'update_available' ) ),
		);
		self::first_listener_throws( self::update( $outer ) );

		// Only the outer call's own last save announced, after every package was checked.
		self::assertSame( array( array( 'no_newer_candidate', 4, $GLOBALS['ran_booster_saves'] ) ), $heard->getArrayCopy() );
		self::assertSame( "{$outer}=checked", end( $GLOBALS['ran_booster_saves'] ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	#[DataProvider( 'update_calls' )]
	public function test_a_write_nested_in_the_final_pre_save_filter_never_announces_the_call( string $transient ): void {
		$heard                                  = $this->update_call_world();
		$GLOBALS['ran_booster_update_calls']    = array( array( self::check( 'no_newer_candidate' ), self::check( 'release_list_failed' ), self::check( 'update_available' ) ) );
		$GLOBALS['ran_booster_pre_set_filters'] = array(
			static function ( string $saving, mixed $value ): void {
				if ( 'checked' === $value && ! isset( $GLOBALS['ran_booster_nested'] ) ) {
					$GLOBALS['ran_booster_nested'] = true;
					set_site_transient( $saving, 'nested' );
				}
			},
		);
		self::first_listener_throws( self::update( $transient ) );

		self::assertSame( array( array( 'no_newer_candidate', 3, array( "{$transient}=preliminary", "{$transient}=nested", "{$transient}=checked" ) ) ), $heard->getArrayCopy() );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	#[DataProvider( 'update_calls' )]
	public function test_a_call_started_from_the_preliminary_save_never_lets_that_save_announce( string $transient ): void {
		$heard                                  = $this->update_call_world();
		$GLOBALS['ran_booster_update_calls']    = array(
			array( self::check( 'no_newer_candidate' ), self::check( 'release_list_failed' ), self::check( 'update_available' ) ),
			array( self::check( 'no_candidates' ), self::check( 'no_candidates' ), self::check( 'no_candidates' ) ),
		);
		$GLOBALS['ran_booster_pre_set_filters'] = array(
			static function ( string $saving, mixed $value ): void {
				if ( 'preliminary' === $value && ! isset( $GLOBALS['ran_booster_started'] ) ) {
					$GLOBALS['ran_booster_started'] = true;
					self::update( $saving )();
				}
			},
		);
		self::first_listener_throws( self::update( $transient ) );

		// The inner call's checks are held through the outer preliminary save; all six run before any announcement.
		self::assertSame( array( array( 'no_candidates', 6, $GLOBALS['ran_booster_saves'] ) ), $heard->getArrayCopy() );
		self::assertSame( "{$transient}=checked", end( $GLOBALS['ran_booster_saves'] ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	#[DataProvider( 'update_calls' )]
	public function test_a_call_started_from_the_initial_read_never_lets_the_preliminary_save_announce( string $transient ): void {
		$heard                               = $this->update_call_world();
		$GLOBALS['ran_booster_update_calls'] = array(
			array( self::check( 'no_newer_candidate' ), self::check( 'release_list_failed' ), self::check( 'update_available' ) ),
			array( self::check( 'no_candidates' ), self::check( 'no_candidates' ), self::check( 'no_candidates' ) ),
		);
		// A site_transient_{$transient} filter on the call's first read starts the same check again.
		$GLOBALS['ran_booster_read_filters'] = array(
			static function ( string $reading ): void {
				if ( ! isset( $GLOBALS['ran_booster_started'] ) ) {
					$GLOBALS['ran_booster_started'] = true;
					self::update( $reading )();
				}
			},
		);
		self::first_listener_throws( self::update( $transient ) );

		// The outer preliminary save released nothing; every inner and outer package ran before the outer final save.
		self::assertSame( array( array( 'no_candidates', 6, $GLOBALS['ran_booster_saves'] ) ), $heard->getArrayCopy() );
		self::assertSame( array( "{$transient}=preliminary", "{$transient}=checked", "{$transient}=preliminary", "{$transient}=checked" ), $GLOBALS['ran_booster_saves'] );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	#[DataProvider( 'update_calls' )]
	public function test_booster_work_between_packages_or_before_a_save_never_announces_the_call_early( string $transient ): void {
		$heard                                  = $this->update_call_world( false );
		$GLOBALS['ran_booster_update_calls']    = array(
			array(
				self::check( 'no_newer_candidate' ),
				// Booster work in another filter between packages, such as clean_url, storing an outcome of its own.
				static fn () => \RAN\Activity\ActivityStore::announce_after( self::check( 'release_list_failed' ) ),
				static fn () => \RAN\Activity\ActivityStore::announce_after( static fn (): null => null ),
				self::check( 'update_available' ),
			),
		);
		$GLOBALS['ran_booster_pre_set_filters'] = array( static fn () => \RAN\Activity\ActivityStore::announce_after( static fn (): null => null ) );
		self::update( $transient )();

		// Every listener ran after all three checks and the call's own second save.
		$saves = array( "{$transient}=preliminary", "{$transient}=checked" );
		self::assertSame( array( array( 'no_newer_candidate', 3, $saves ), array( 'release_list_failed', 3, $saves ), array( 'update_available', 3, $saves ) ), $heard->getArrayCopy() );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_an_update_call_an_exception_unwound_releases_its_outcomes_at_the_next_announcement(): void {
		$heard                               = $this->update_call_world( false );
		$failure                             = new \LogicException( 'Package filter failed.' );
		$GLOBALS['ran_booster_update_calls'] = array(
			array(
				self::check( 'no_newer_candidate' ),
				static function () use ( $failure ): never {
					throw $failure;
				},
			),
		);
		// WordPress pops no hook an exception unwinds, so its hostname filter stays on the current-filter list.
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- This separate process models the hook WordPress leaves behind.
		$GLOBALS['wp_current_filter'][] = 'update_plugins_github.com';
		try {
			wp_update_plugins();
		} catch ( \LogicException $caught ) {
			self::assertSame( $failure, $caught );
		}
		self::assertSame( array(), $heard->getArrayCopy() );

		// The next Booster operation delivers the stranded outcome and its own, each once.
		\RAN\Activity\ActivityStore::announce_after( self::check( 'update_available' ) );
		self::assertSame( array( 'no_newer_candidate', 'update_available' ), array_column( $heard->getArrayCopy(), 0 ) );
		\RAN\Activity\ActivityStore::announce_held();
		self::assertCount( 2, $heard );
	}

	public function test_a_method_named_like_an_update_call_holds_nothing(): void {
		[$registrar] = $this->recording_world();
		$fired       = new \ArrayObject();
		$GLOBALS['ran_booster_activity_listeners']['ran_booster_activity_recorded'] = static function ( array $record ) use ( $fired ): void {
			$fired->append( $record['reason'] );
		};
		$wrapper = new class() {
			public function wp_update_plugins( \Closure $check ): void {
				$check();
			}

			public function wp_update_themes( \Closure $check ): void {
				$check();
			}
		};
		try {
			// Only WordPress's global functions hold: a check inside a method of the same name announces at once.
			$wrapper->wp_update_plugins( fn () => $this->emit_check( $registrar, 'succeeded', 'no_newer_candidate' ) );
			self::assertSame( array( 'no_newer_candidate' ), $fired->getArrayCopy() );
			$wrapper->wp_update_themes( fn () => $this->emit_check( $registrar, 'succeeded', 'update_available' ) );
			self::assertCount( 2, $fired );
		} finally {
			unset( $GLOBALS['ran_booster_activity_listeners'] );
			\RAN\Activity\ActivityStore::announce_held();
		}
	}

	public function test_last_check_reads_the_stored_row_the_notice_and_the_status_row_share(): void {
		[$registrar, , $connection] = $this->recording_world();
		self::assertNull( $registrar->last_check( 'plugin', self::NATIVE_PLUGIN ) );

		$this->emit_check( $registrar, 'succeeded', 'no_newer_candidate' );
		$check = $registrar->last_check( 'plugin', self::NATIVE_PLUGIN );
		self::assertIsArray( $check );
		self::assertSame( array( 1, 'succeeded', 'no_newer_candidate' ), array( $check['id'], $check['status'], $check['reason'] ) );
		self::assertSame( strtotime( $connection->rows[0]['started_at'] . ' UTC' ), $check['checked_at'] );

		// A rate-limited check stores the same qualified reason the request observed.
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
		// Without the rate limit, the listing failure keeps its own reason.
		$this->emit_check( $registrar, 'failed', 'release_list_failed' );
		self::assertSame( 'failed:release_list_failed', $this->recorded( $connection )[2] );

		// A later skip leaves the earlier dated result readable.
		$this->emit_check( $registrar, 'skipped', 'discovery_not_admitted' );
		$latest = $registrar->last_check( 'plugin', self::NATIVE_PLUGIN );
		self::assertIsArray( $latest );
		self::assertSame( 3, $latest['id'] );

		// An unreadable store is never read as an empty history.
		$connection->fail_reads = true;
		self::assertFalse( $registrar->last_check( 'plugin', self::NATIVE_PLUGIN ) );
	}

	public function test_last_check_never_reads_a_missing_or_malformed_time_as_now(): void {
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
	}

	public function test_last_check_never_returns_a_check_for_an_earlier_track_or_settings_revision(): void {
		[$registrar, $activity] = $this->recording_world();
		$this->emit_check( $registrar, 'succeeded', 'update_available' );
		self::assertIsArray( $registrar->last_check( 'plugin', self::NATIVE_PLUGIN ) );

		// A track change commits a new source revision, which starts a new check context.
		$changed     = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::DISABLED, source_revision: 2 );
		[$after]     = $this->native_plugin_registrar( $changed, activity: $activity );
		[$no_record] = $this->native_plugin_registrar( $changed );
		self::assertNull( $after->last_check( 'plugin', self::NATIVE_PLUGIN ) );
		self::assertFalse( $no_record->last_check( 'plugin', self::NATIVE_PLUGIN ) );
		$branch      = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::DISABLED, source: PackageSource::BRANCH );
		[$on_branch] = $this->native_plugin_registrar( $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::DISABLED ), $branch, $activity );
		self::assertNull( $on_branch->last_check( 'plugin', self::NATIVE_PLUGIN ) );
	}

	public function test_background_skipped_checks_record_once_per_kind_inside_the_heartbeat(): void {
		[$registrar, , $connection] = $this->recording_world();
		$this->emit_check( $registrar, 'succeeded', 'no_newer_candidate' );
		$this->emit_check( $registrar, 'skipped', 'policy_disabled' );
		$this->emit_check( $registrar, 'skipped', 'policy_disabled' );
		$this->emit_check( $registrar, 'skipped', 'policy_disabled' );
		self::assertSame( array( 'succeeded:no_newer_candidate', 'skipped:policy_disabled' ), $this->recorded( $connection ) );
		// A different skip reason is a different fact; the repeat of it is dropped in turn.
		$this->emit_check( $registrar, 'skipped', 'policy_forced_off' );
		$this->emit_check( $registrar, 'skipped', 'policy_forced_off' );
		self::assertSame( array( 'succeeded:no_newer_candidate', 'skipped:policy_disabled', 'skipped:policy_forced_off' ), $this->recorded( $connection ) );
		// Nothing is left unfinished by a dropped repeat.
		self::assertNotContains( 'incomplete', array_column( $connection->rows, 'status' ) );
	}

	public function test_a_repeated_skip_older_than_the_heartbeat_records_one_more_row(): void {
		[$registrar, , $connection] = $this->recording_world();
		$this->emit_check( $registrar, 'skipped', 'policy_disabled' );
		$connection->rows[0]['started_at'] = gmdate( 'Y-m-d H:i:s', time() - \RAN\Activity\ActivityStore::SKIPPED_HEARTBEAT - 60 );
		$this->emit_check( $registrar, 'skipped', 'policy_disabled' );
		$this->emit_check( $registrar, 'skipped', 'policy_disabled' );
		self::assertSame( array( 'skipped:policy_disabled', 'skipped:policy_disabled' ), $this->recorded( $connection ) );
		$connection->rows[1]['started_at'] = gmdate( 'Y-m-d H:i:s', time() - \RAN\Activity\ActivityStore::SKIPPED_HEARTBEAT + 120 );
		$this->emit_check( $registrar, 'skipped', 'policy_disabled' );
		self::assertCount( 2, $connection->rows, 'Just inside the interval is still a repeat.' );
	}

	public function test_a_manual_check_records_every_row_and_never_reads_history_first(): void {
		[$registrar, , $connection] = $this->recording_world();
		$this->emit_check( $registrar, 'skipped', 'policy_disabled' );
		$registrar->mark_manual_check( 'plugin', self::NATIVE_PLUGIN );
		$connection->fail_reads = true;
		$this->emit_check( $registrar, 'skipped', 'policy_disabled' );
		$this->emit_check( $registrar, 'skipped', 'policy_disabled' );
		self::assertSame( array( 'skipped:policy_disabled', 'skipped:policy_disabled', 'skipped:policy_disabled' ), $this->recorded( $connection ) );
	}

	public function test_an_unreadable_history_drops_a_background_skip_instead_of_recording_blind(): void {
		[$registrar, , $connection] = $this->recording_world();
		$connection->fail_reads     = true;
		$this->emit_check( $registrar, 'skipped', 'policy_disabled' );
		self::assertSame( array(), $this->recorded( $connection ) );
		// Only the policy skips are thinned: a real check result is never dropped by this rule.
		$this->emit_check( $registrar, 'failed', 'release_list_failed' );
		self::assertSame( array( 'failed:release_list_failed' ), $this->recorded( $connection ) );
	}

	public function test_last_recorded_check_leads_with_the_latest_established_result(): void {
		[$registrar, $activity, $connection, $package] = $this->recording_world();
		self::assertSame( 'none', $this->latest_check_row( $activity, $package ) );
		$this->emit_check( $registrar, 'skipped', 'policy_disabled' );
		self::assertSame( 'skipped:policy_disabled', $this->latest_check_row( $activity, $package ), 'With nothing established the skip is shown.' );
		$registrar->mark_manual_check( 'plugin', self::NATIVE_PLUGIN );
		$this->emit_check( $registrar, 'succeeded', 'newer_release_observed' );
		// A later background skip of another kind is recorded, yet the manual result still leads.
		$this->emit_check( $registrar, 'skipped', 'policy_forced_off' );
		self::assertSame( array( 'skipped:policy_disabled', 'succeeded:newer_release_observed', 'skipped:policy_forced_off' ), $this->recorded( $connection ) );
		self::assertSame( 'succeeded:newer_release_observed', $this->latest_check_row( $activity, $package ) );
		$this->emit_check( $registrar, 'rejected', 'candidate_rejected' );
		self::assertSame( 'rejected:candidate_rejected', $this->latest_check_row( $activity, $package ), 'A newer rejected or failed result leads over the older one and over skips.' );
	}

	public function test_each_package_context_thins_its_skips_independently(): void {
		$connection                              = new \RAN\Tests\Activity\InMemoryActivityConnection();
		$store                                   = new \RAN\Activity\ActivityStore( $connection );
		$GLOBALS['ran_booster_activity_options'] = array( \RAN\Activity\ActivityStore::VERSION_OPTION => \RAN\Activity\ActivityStore::SCHEMA_VERSION );
		$kept                                    = array();
		$tokens                                  = array(
			'one/one.php' => \RAN\AdoptionIdentity::create( 'gh', '123' ),
			'two/two.php' => \RAN\AdoptionIdentity::create( 'gh', '123' ),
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
			$id      = $store->begin( 'gh', new \RAN\Activity\ActivityRequest( 'release.check', new RepositoryReference( 'owner/repository', '123', false, null ), 'plugin', $identity ), $capture );
			self::assertNotNull( $id );
			if ( ! $store->discard_repeated_skip( $id, 'policy_disabled' ) ) {
				$store->complete( $id, 'skipped', 'policy_disabled' );
				$kept[] = $identity;
			}
		}
		self::assertSame( array( 'one/one.php', 'two/two.php' ), $kept );
	}

	public function test_manual_check_releases_records_after_background_skips_and_repeats_inside_the_cooldown(): void {
		[$registrar, $activity, $connection, $package] = $this->recording_world();
		$plugins                                       = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
		$store  = new RuntimeReleaseStore( array( "plugin\0" . self::NATIVE_PLUGIN => new ManagedReleaseConfiguration( 'example', 'example.php' ) ) );
		$facade = $this->facade(
			$plugins,
			$this->createStub( ThemeRepository::class ),
			$store,
			$registrar,
			new RuntimeUpdaterLock(),
			$this->release_metadata_registry(),
			static fn (): bool => true,
			static function (): void {},
			null,
			static fn (): bool => true,
			check_without_offer: function () use ( $registrar ): array {
				$this->emit_check( $registrar, 'skipped', 'policy_disabled' );

				return array(
					'status'  => 'skipped',
					'reason'  => 'policy_disabled',
					'offered' => false,
				);
			}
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
