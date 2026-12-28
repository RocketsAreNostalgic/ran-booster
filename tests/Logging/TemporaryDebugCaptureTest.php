<?php
/**
 * Unit and concurrency tests for TemporaryDebugCapture file locking and failure handling.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Tests\Logging;

use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\Logging\TemporaryDebugCapture;
use RAN\Tests\Support\AssertsExceptions;
use RuntimeException;
use Throwable;

#[CoversClass( TemporaryDebugCapture::class )]
final class TemporaryDebugCaptureTest extends TestCase {
	use AssertsExceptions;

	private string $directory;
	private string $secrets_path;
	private string $capture_path;
	private int $now;

	#[Before]
	protected function set_up(): void {
		$this->directory    = sys_get_temp_dir() . '/ran-booster-debug-' . bin2hex( random_bytes( 8 ) );
		$this->secrets_path = $this->directory . '/custom-secrets.php';
		$this->capture_path = $this->directory . '/ran-booster-debug.php';
		$this->now          = strtotime( '2026-07-23T12:00:00Z' );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Native I/O controls the isolated test fixture without requiring WordPress filesystem bootstrap.
		self::assertTrue( mkdir( $this->directory, 0700 ) );
	}

	#[After]
	protected function tear_down(): void {
		if ( ! is_dir( $this->directory ) ) {
			return;
		}
		self::set_mode( $this->directory, 0700 );
		foreach ( array( $this->capture_path, $this->capture_path . '.lock', $this->directory . '/link-target' ) as $path ) {
			if ( is_link( $path ) || is_file( $path ) ) {
				self::unlink_path( $path );
			}
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Native I/O cleans up the isolated fixture directory.
		self::assertTrue( rmdir( $this->directory ) );
	}

	public function test_sampling_shares_latest_timestamp_with_ordinary_writes_and_survives_eviction_and_rollback(): void {
		$capture = $this->capture();
		self::assertFalse( $capture->append( 'no active capture', 5 ) );
		$capture->start();
		self::assertTrue( $capture->append( 'sample', 5 ) );
		$this->now += 4;
		self::assertFalse( $this->capture()->append( 'early', 5 ) );
		self::assertTrue( $capture->append( 'ordinary' ) );
		$this->now += 4;
		self::assertFalse( $capture->append( 'ordinary suppresses sample', 5 ) );
		++$this->now;
		self::assertTrue( $capture->append( 'exact threshold', 5 ) );
		$future     = $this->now;
		$this->now -= 10;
		self::assertFalse( $capture->append( 'rollback sample with future entry', 5 ) );
		self::assertTrue( $capture->append( 'ordinary rollback remains writable' ) );
		self::assertSame( gmdate( 'Y-m-d\TH:i:s\Z', $future ), $capture->snapshot()['entries'][2]['at'] );
		self::assertFalse( $capture->append( 'ordinary append does not hide future entry', 5 ) );
		for ( $index = 0; $index < 401; ++$index ) {
			self::assertTrue( $this->capture()->append( 'rollback ordinary' ) );
			self::assertFalse( $capture->append( 'rollback sample', 5 ) );
		}
		self::assertCount( 400, $capture->snapshot()['entries'] );
		self::assertNotContains( gmdate( 'Y-m-d\TH:i:s\Z', $future ), array_column( $capture->snapshot()['entries'], 'at' ) );
		$this->now += 5;
		self::assertTrue( $capture->append( 'accepted early sample after rollback eviction', 5 ) );
		self::assertLessThan( $future, $this->now );
		$this->now = $future;
		for ( $index = 0; $index < 401; ++$index ) {
			self::assertTrue( $capture->append( 'ordinary eviction' ) );
		}
		self::assertCount( 400, $capture->snapshot()['entries'] );
		self::assertFalse( $capture->append( 'evicted marker cannot bypass interval', 5 ) );
		$this->now += 5;
		self::assertTrue( $capture->append( 'after eviction threshold', 5 ) );
		$capture->stop();
		self::assertFalse( $capture->append( 'stopped', 5 ) );
		$capture->start();
		self::assertTrue( $capture->append( 'fresh window', 5 ) );
		$this->now += 3600;
		self::assertFalse( $capture->append( 'expired window', 5 ) );
	}

	public function test_newest_timestamp_need_not_be_the_last_record(): void {
		$capture = $this->capture();
		$capture->start();
		self::assertTrue( $capture->append( 'first' ) );
		$this->now += 10;
		self::assertTrue( $capture->append( 'newest' ) );

		$lines                   = explode( "\n", self::read_bytes( $this->capture_path ) );
		[ $lines[2], $lines[3] ] = array( $lines[3], $lines[2] );
		self::write_bytes( $this->capture_path, implode( "\n", $lines ) );

		$this->now -= 5;
		self::assertTrue( $capture->append( 'ordinary rollback' ) );
		self::assertFalse( $capture->append( 'sample rollback', 5 ) );
		$this->now += 9;
		self::assertFalse( $capture->append( 'four seconds after newest', 5 ) );
		++$this->now;
		self::assertTrue( $capture->append( 'five seconds after newest', 5 ) );
	}

	public function test_self_file_lock_serializes_concurrent_appends_and_enforces_sampling(): void {
		$capture = $this->capture();
		$capture->start();

		// 1. Concurrent sampled appends: exactly one winner, valid JSON, no .lock sidecar.
		self::assert_single_winner_workers( $this->run_workers( 4, 'exit($capture->append("concurrent sample", 5) ? 0 : 1);' ) );
		self::assertCount( 1, $capture->snapshot()['entries'] );
		self::assertFileDoesNotExist( $this->capture_path . '.lock' );

		// 2. Concurrent ordinary appends: all writers succeed without corrupting the JSON document.
		foreach ( $this->run_workers( 6, 'exit($capture->append("worker-" . $argv[4]) ? 0 : 1);', true ) as $result ) {
			self::assert_clean_worker_result( $result );
		}
		$snapshot = $capture->snapshot();
		self::assertSame( 'active', $snapshot['state'] );
		self::assertCount( 7, $snapshot['entries'] );
		self::assertFileDoesNotExist( $this->capture_path . '.lock' );
	}

	public function test_concurrent_deletes_are_idempotent_without_throwing(): void {
		$capture = $this->capture();
		$capture->start();
		$capture->append( '[ran-booster] delete race' );

		// 1. Deterministic lock-wait race: parent holds LOCK_EX, child enters delete(), parent unlinks and unlocks.
		$result = $this->run_locked_race(
			'exit($capture->delete() ? 0 : 1);',
			function (): void {
				self::unlink_path( $this->capture_path );
			}
		);
		self::assert_clean_worker_result( $result, 1 );
		self::assertFileDoesNotExist( $this->capture_path );

		// 2. Multi-process racing deletes: exactly one returns true, losers return false with no warnings or exceptions.
		$capture->start();
		self::assert_single_winner_workers( $this->run_workers( 5, 'exit($capture->delete() ? 0 : 1);' ) );
		self::assertFileDoesNotExist( $this->capture_path );
		self::assertFileDoesNotExist( $this->capture_path . '.lock' );
	}

	public function test_vanished_inode_replaced_by_new_capture_or_symlink_behaves_safely(): void {
		$capture  = $this->capture();
		$recreate = function () use ( $capture ): void {
			self::unlink_path( $this->capture_path );
			$capture->start();
		};

		// 1. delete() waiting on unlinked inode X returns false without deleting recreated inode Y.
		$capture->start();
		$delete_race = $this->run_locked_race(
			'exit($capture->delete() ? 0 : 1);',
			static function () use ( $recreate, $capture ): void {
				$recreate();
				self::assertTrue( $capture->append( '[ran-booster] survivor' ) );
			}
		);
		self::assert_clean_worker_result( $delete_race, 1 );
		$survivor = $capture->snapshot();
		self::assertSame( 'active', $survivor['state'] );
		self::assertCount( 1, $survivor['entries'] );
		self::assertSame( '[ran-booster] survivor', $survivor['entries'][0]['line'] );

		// 2. stop() waiting on unlinked inode X returns inactive without stopping recreated inode Y.
		$stop_race = $this->run_locked_race( '$s = $capture->stop(); fwrite(STDOUT, $s["state"] . "\n");', $recreate );
		self::assert_clean_worker_result( $stop_race, 0, "inactive\n" );
		self::assertSame( 'active', $capture->snapshot()['state'] );

		// 3. start() waiting on unlinked inode X retries cleanly onto recreated inode Y.
		$start_race = $this->run_locked_race( '$s = $capture->start(); fwrite(STDOUT, $s["state"] . "\n");', $recreate );
		self::assert_clean_worker_result( $start_race, 0, "active\n" );

		// 4. Symlink replacement while waiting on unlinked inode X is still refused by delete(), start(), and stop().
		foreach ( array( 'delete', 'start', 'stop' ) as $method ) {
			if ( is_link( $this->capture_path ) ) {
				self::unlink_path( $this->capture_path );
			}
			$capture->start();
			$symlink_race = $this->run_locked_race(
				sprintf( 'try { $capture->%s(); exit(0); } catch (\RuntimeException $e) { fwrite(STDOUT, $e->getMessage()); exit(2); }', $method ),
				function (): void {
					self::unlink_path( $this->capture_path );
					$this->seed_symlink( $this->capture_path );
				}
			);
			self::assert_clean_worker_result( $symlink_race, 2, null, $method );
			self::assertStringContainsString( 'invalid Booster debug capture', trim( $symlink_race['stdout'] ), $method );
			self::assertTrue( is_link( $this->capture_path ), $method );
		}
		self::unlink_path( $this->capture_path );
	}

	public function test_concurrent_start_delete_and_append_stress_never_throws(): void {
		$capture = $this->capture();
		$capture->start();

		$stress_code = '$id = (int) $argv[4]; for ($i = 0; $i < 40; ++$i) { $op = ($id + $i) % 5; if (0 === $op) { $capture->start(); } elseif (1 === $op) { $capture->delete(); } elseif (2 === $op) { $capture->append("stress-" . $id . "-" . $i); } elseif (3 === $op) { $capture->stop(); } else { $s = $capture->snapshot(); if (!in_array($s["state"], array("active", "retained", "inactive"), true)) { fwrite(STDERR, "unexpected-state:" . $s["state"] . "\n"); exit(3); } } } exit(0);';
		foreach ( $this->run_workers( 8, $stress_code, true ) as $result ) {
			self::assert_clean_worker_result( $result );
		}
		self::assertContains( $capture->snapshot()['state'], array( 'active', 'retained', 'inactive' ) );
		self::assertFileDoesNotExist( $this->capture_path . '.lock' );
		self::assertSame( array(), glob( $this->directory . '/.ran-booster-debug-*' ) );
	}

	public function test_stop_handles_delayed_initialization_race_and_start_never_publishes_zero_byte_file(): void {
		$capture = $this->capture();

		// 1. Deterministic repro of the >2ms empty-file initialization race in stop().
		self::write_bytes( $this->capture_path, '' );
		$waiter = $this->spawn_worker( '$s = $capture->stop(); fwrite(STDOUT, $s["state"] . "\n");', array(), true );
		usleep( 4000 );
		$capture->start();
		self::assert_clean_worker_result( self::finish_worker( $waiter ), 0, "retained\n" );
		self::assertSame( 'retained', $capture->snapshot()['state'] );

		// 2. A genuinely persisted empty 0-byte capture still fails closed in stop().
		self::assertTrue( $capture->delete() );
		self::write_bytes( $this->capture_path, '' );
		self::assert_throws(
			RuntimeException::class,
			static fn(): array => $capture->stop(),
			'Expected stop() to reject a persisted empty capture file.',
			'The Booster debug capture guard is invalid.'
		);
		self::assertTrue( $capture->delete() );

		// 3. Repeated concurrent delete()+start() cycles never expose a 0-byte file to locked readers or stop()/snapshot().
		$observer_code = '$path = $argv[4]; $deadline = microtime(true) + 0.4; while (microtime(true) < $deadline) { $h = @fopen($path, "rb"); if (is_resource($h)) { if (flock($h, LOCK_SH)) { $st = fstat($h); if (is_array($st) && $st["nlink"] > 0 && 0 === $st["size"]) { flock($h, LOCK_UN); fclose($h); fwrite(STDERR, "observed-zero-byte-capture\n"); exit(4); } flock($h, LOCK_UN); } fclose($h); } $s = $capture->snapshot(); if (!in_array($s["state"], array("active", "retained", "inactive"), true)) { fwrite(STDERR, "unexpected-state:" . $s["state"] . "\n"); exit(3); } $capture->stop(); } exit(0);';
		$observer      = $this->spawn_worker( $observer_code, array( $this->capture_path ), true );
		for ( $cycle = 0; $cycle < 80; ++$cycle ) {
			$capture->delete();
			$capture->start();
		}
		self::assert_clean_worker_result( self::finish_worker( $observer ) );
		self::assertSame( array(), glob( $this->directory . '/.ran-booster-debug-*' ) );
	}

	public function test_read_only_0400_capture_can_be_verified_and_deleted(): void {
		$capture  = $this->capture();
		$warnings = array();
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Assert zero PHP warnings during read-only fallback deletion.
		set_error_handler(
			static function ( int $severity, string $message ) use ( &$warnings ): bool {
				$warnings[] = $severity . ':' . $message;

				return true;
			}
		);
		try {
			$capture->start();
			self::set_mode( $this->capture_path, 0400 );
			$capture->assert_managed_storage_deletable();
			$capture->delete_managed_storage();
			self::assertFileDoesNotExist( $this->capture_path );

			$capture->start();
			self::set_mode( $this->capture_path, 0400 );
			self::assertFalse( $capture->append( '[ran-booster] attempt finished {"attempt_id":1}' ) );
			self::assertTrue( $capture->delete() );
			self::assertFileDoesNotExist( $this->capture_path );
		} finally {
			restore_error_handler();
		}
		self::assertSame( array(), $warnings );
	}

	/** @return array<string, array{string}> */
	public static function provide_crash_truncated_captures(): array {
		return array(
			'empty 0-byte file'     => array( '' ),
			'partial exit guard'    => array( '<?php ex' ),
			'guard without newline' => array( '<?php exit; ?>' ),
			'header only'           => array( "<?php exit; ?>\n" ),
			'truncated metadata'    => array( "<?php exit; ?>\n{\"owner\":\"ran-boost" ),
			'truncated entry'       => array( "<?php exit; ?>\n{\"owner\":\"ran-booster\",\"format\":1,\"active_until\":\"2026-07-23T13:00:00Z\",\"expires_at\":\"2026-07-24T13:00:00Z\"}\n{\"at\":\"2026-07-23T12:00:00Z\",\"line\":\"trunc" ),
		);
	}

	#[DataProvider( 'provide_crash_truncated_captures' )]
	public function test_crash_truncated_and_empty_capture_can_be_deleted_restarted_and_uninstalled( string $corrupt_bytes ): void {
		$capture = $this->capture();
		self::write_bytes( $this->capture_path, $corrupt_bytes );

		self::assertSame( 'malformed', $capture->snapshot()['state'] );
		self::assertFalse( $capture->append( '[ran-booster] ignored' ) );
		self::assert_mutation_refused( static fn(): array => $capture->stop() );

		// Uninstall preflight and deletion must succeed cleanly.
		$capture->assert_managed_storage_deletable();
		$capture->delete_managed_storage();
		self::assertFileDoesNotExist( $this->capture_path );

		// Explicit delete() must also remove the crash-truncated file.
		self::write_bytes( $this->capture_path, $corrupt_bytes );
		self::assertTrue( $capture->delete() );
		self::assertFileDoesNotExist( $this->capture_path );

		// Restarting via start() must cleanly replace the crash-truncated file.
		self::write_bytes( $this->capture_path, $corrupt_bytes );
		$restarted = $capture->start();
		self::assertSame( 'active', $restarted['state'] );
		self::assertSame( array(), $restarted['entries'] );
		self::assertTrue( $capture->delete() );
	}

	public function test_capture_uses_fixed_sibling_without_lock_file_and_supports_complete_lifecycle(): void {
		$capture = $this->capture();

		self::assertSame( 'inactive', $capture->snapshot()['state'] );

		$started = $capture->start();
		self::assertSame( 'active', $started['state'] );
		self::assertSame( '2026-07-23T13:00:00Z', $started['active_until'] );
		self::assertSame( '2026-07-24T13:00:00Z', $started['expires_at'] );
		self::assertFileDoesNotExist( $this->capture_path . '.lock' );
		$bytes = self::read_bytes( $this->capture_path );
		self::assertStringStartsWith( "<?php exit; ?>\n", $bytes );
		self::assertStringContainsString( '"owner":"ran-booster"', $bytes );

		self::assertTrue( $capture->append( "[ran-booster] first\nline" ) );
		$snapshot = $capture->snapshot();
		self::assertSame( 'active', $snapshot['state'] );
		self::assertSame(
			array(
				array(
					'at'   => '2026-07-23T12:00:00Z',
					'line' => '[ran-booster] first line',
				),
			),
			$snapshot['entries']
		);

		$this->now += 600;
		$stopped    = $capture->stop();
		self::assertSame( 'retained', $stopped['state'] );
		self::assertSame( '2026-07-23T12:10:00Z', $stopped['active_until'] );
		self::assertSame( '2026-07-24T12:10:00Z', $stopped['expires_at'] );
		self::assertFalse( $capture->append( '[ran-booster] ignored' ) );

		self::assertTrue( $capture->delete() );
		self::assertFileDoesNotExist( $this->capture_path );
		self::assertFalse( $capture->delete() );
		self::assertSame( 'inactive', $capture->snapshot()['state'] );
	}

	public function test_capture_works_with_non_0700_directory_and_non_0600_file_modes(): void {
		self::set_mode( $this->directory, 0755 );
		$capture = $this->capture();
		$capture->start();
		self::set_mode( $this->capture_path, 0644 );

		self::assertSame( 'active', $capture->snapshot()['state'] );
		self::assertTrue( $capture->append( '[ran-booster] relaxed mode' ) );
		self::assertCount( 1, $capture->snapshot()['entries'] );
	}

	public function test_managed_storage_deletion_removes_owned_capture_and_legacy_lock_idempotently(): void {
		$capture = $this->capture();
		$capture->start();
		self::write_bytes( $this->capture_path . '.lock', '' );
		$contents = self::read_bytes( $this->capture_path );

		$capture->assert_managed_storage_deletable();
		self::assertSame( $contents, self::read_bytes( $this->capture_path ) );

		$capture->delete_managed_storage();
		self::assertFileDoesNotExist( $this->capture_path );
		self::assertFileDoesNotExist( $this->capture_path . '.lock' );

		$capture->delete_managed_storage();
		self::assertFileDoesNotExist( $this->capture_path );
		self::assertFileDoesNotExist( $this->capture_path . '.lock' );
	}

	public function test_managed_storage_deletion_removes_capture_without_any_lock_file(): void {
		$capture = $this->capture();
		$capture->start();
		self::assertFileDoesNotExist( $this->capture_path . '.lock' );

		$capture->assert_managed_storage_deletable();
		$capture->delete_managed_storage();

		self::assertFileDoesNotExist( $this->capture_path );
	}

	public function test_managed_storage_deletion_retains_foreign_or_symlinked_material(): void {
		$capture = $this->capture();
		self::write_bytes( $this->capture_path, "<?php exit; ?>\n{\"owner\":\"someone-else\"}\n" );
		self::assert_mutation_refused( static fn() => $capture->delete_managed_storage() );
		self::assertFileExists( $this->capture_path );

		self::unlink_path( $this->capture_path );
		$this->seed_symlink( $this->capture_path . '.lock' );
		self::assert_mutation_refused( static fn() => $capture->delete_managed_storage() );
		self::assertTrue( is_link( $this->capture_path . '.lock' ) );
	}

	public function test_start_resets_an_owned_capture_and_natural_end_is_retained(): void {
		$capture = $this->capture();
		$capture->start();
		$capture->append( '[ran-booster] old' );

		$this->now += 3600;
		$retained   = $capture->snapshot();
		self::assertSame( 'retained', $retained['state'] );
		self::assertCount( 1, $retained['entries'] );
		self::assertFalse( $capture->append( '[ran-booster] too late' ) );

		$restarted = $capture->start();
		self::assertSame( 'active', $restarted['state'] );
		self::assertSame( array(), $restarted['entries'] );
		self::assertSame( '2026-07-23T14:00:00Z', $restarted['active_until'] );
	}

	/** @return array<string, array{?string}> */
	public static function provide_legacy_metadata_cases(): array {
		return array(
			'active'  => array( null ),
			'stopped' => array( '2026-07-23T11:30:00Z' ),
		);
	}

	#[DataProvider( 'provide_legacy_metadata_cases' )]
	public function test_legacy_capture_is_rejected_without_mutation( ?string $stopped_at ): void {
		$metadata = array(
			'owner'        => 'ran-booster',
			'format'       => 1,
			'started_at'   => '2026-07-23T11:00:00Z',
			'active_until' => '2026-07-23T13:00:00Z',
			'stopped_at'   => $stopped_at,
			'expires_at'   => '2026-07-24T13:00:00Z',
		);
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Native JSON encodes the isolated fixture without requiring WordPress bootstrap.
		$contents = "<?php exit; ?>\n" . json_encode( $metadata, JSON_THROW_ON_ERROR ) . "\n";
		self::write_bytes( $this->capture_path, $contents );

		$capture = $this->capture();
		self::assertSame( 'malformed', $capture->snapshot()['state'] );
		self::assertFalse( $capture->append( 'sample refused', 5 ) );
		self::assertFalse( $capture->append( '[ran-booster] refused' ) );
		self::assert_mutation_refused( static fn(): array => $capture->start() );
		self::assert_mutation_refused( static fn(): array => $capture->stop() );
		self::assert_mutation_refused( static fn(): bool => $capture->delete() );
		self::assert_mutation_refused( static fn() => $capture->delete_managed_storage() );
		self::assertSame( $contents, self::read_bytes( $this->capture_path ) );
	}

	public function test_expired_capture_is_lazily_deleted_and_becomes_inactive(): void {
		$capture = $this->capture();
		$capture->start();
		$capture->append( '[ran-booster] expiring' );

		$this->now += 3600 + 86400;
		$snapshot   = $capture->snapshot();

		self::assertSame( 'inactive', $snapshot['state'] );
		self::assertSame( array(), $snapshot['entries'] );
		self::assertFileDoesNotExist( $this->capture_path );
		self::assertSame( 'inactive', $capture->snapshot()['state'] );
	}

	public function test_entry_count_entry_size_and_file_size_remain_bounded(): void {
		$capture = $this->capture();
		$capture->start();

		for ( $index = 0; $index < 405; ++$index ) {
			self::assertTrue( $capture->append( '[ran-booster] event-' . $index ) );
		}

		$snapshot = $capture->snapshot();
		self::assertCount( 400, $snapshot['entries'] );
		self::assertSame( '[ran-booster] event-5', $snapshot['entries'][0]['line'] );
		self::assertSame( '[ran-booster] event-404', $snapshot['entries'][399]['line'] );

		for ( $index = 0; $index < 100; ++$index ) {
			self::assertTrue( $capture->append( '[ran-booster] ' . str_repeat( 'x', 10000 ) . '-' . $index ) );
		}

		clearstatcache( true, $this->capture_path );
		self::assertLessThanOrEqual( 262144, filesize( $this->capture_path ) );

		$lines = array_slice( explode( "\n", self::read_bytes( $this->capture_path ) ), 2 );
		foreach ( array_filter( $lines, static fn( string $line ): bool => '' !== $line ) as $line ) {
			self::assertLessThanOrEqual( 4096, strlen( $line ) );
		}
	}

	public function test_foreign_malformed_and_symlinked_files_are_never_overwritten_or_deleted(): void {
		$capture = $this->capture();
		foreach ( array( "<?php exit; ?>\n{\"owner\":\"someone-else\"}\n", '<?php echo 1;', 'hello', "not-a-capture\n" ) as $foreign_bytes ) {
			self::write_bytes( $this->capture_path, $foreign_bytes );
			self::assert_malformed_capture_refused( $capture, $foreign_bytes );
			self::assertFileExists( $this->capture_path, $foreign_bytes );
			self::unlink_path( $this->capture_path );
		}

		$this->seed_symlink( $this->capture_path );
		self::assert_malformed_capture_refused( $capture, 'symlink' );
		self::assertTrue( is_link( $this->capture_path ) );
	}

	public function test_unavailable_location_and_append_failures_are_fail_open(): void {
		$capture = new TemporaryDebugCapture( $this->directory . '/missing/secrets.json' );

		self::assertSame( 'unavailable', $capture->snapshot()['state'] );
		self::assertFalse( $capture->append( 'sample unavailable', 5 ) );
		self::assertFalse( $capture->append( '[ran-booster] ignored' ) );
		self::assert_mutation_refused( static fn(): array => $capture->start() );

		$available = $this->capture();
		$available->start();
		self::set_mode( $this->directory, 0500 );
		self::assertSame( 'unavailable', $available->snapshot()['state'] );
		self::assertFalse( $available->append( 'sample unavailable', 5 ) );
		self::assert_mutation_refused( static fn(): array => $available->start() );
	}

	private function capture(): TemporaryDebugCapture {
		return new TemporaryDebugCapture( $this->secrets_path, fn(): int => $this->now );
	}

	/**
	 * Spawn an independent PHP worker with $capture initialized against the test directory and clock.
	 *
	 * @param list<string> $extra_args
	 * @return array{process: resource, stdout: resource, stderr: resource}
	 */
	private function spawn_worker( string $body, array $extra_args = array(), bool $await_ready = false ): array {
		$code    = 'require $argv[1]; require dirname($argv[1], 2) . "/tests/Support/WordPressTestStubs.php"; '
			. '$capture = new \RAN\Logging\TemporaryDebugCapture($argv[2], static fn(): int => (int) $argv[3]); '
			. ( $await_ready ? 'fwrite(STDOUT, "ready\n"); fflush(STDOUT); ' : '' )
			. $body;
		$command = array(
			PHP_BINARY,
			'-d',
			'display_errors=stderr',
			'-d',
			'error_reporting=-1',
			'-r',
			$code,
			dirname( __DIR__, 2 ) . '/vendor/autoload.php',
			$this->secrets_path,
			(string) $this->now,
			...$extra_args,
		);
		$pipes   = array();
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- Independent PHP workers exercise cross-process flock serialization and concurrent races.
		$process = proc_open(
			$command,
			array(
				1 => array( 'pipe', 'w' ),
				2 => array( 'pipe', 'w' ),
			),
			$pipes
		);
		self::assertIsResource( $process );
		self::assertArrayHasKey( 1, $pipes );
		self::assertArrayHasKey( 2, $pipes );
		if ( $await_ready ) {
			self::assertSame( "ready\n", fgets( $pipes[1] ) );
		}

		return array(
			'process' => $process,
			'stdout'  => $pipes[1],
			'stderr'  => $pipes[2],
		);
	}

	/**
	 * Drain pipes, close handles, and collect exit status and output for a spawned worker.
	 *
	 * @param array{process: resource, stdout: resource, stderr: resource} $worker
	 * @return array{exit: int, stdout: string, stderr: string}
	 */
	private static function finish_worker( array $worker ): array {
		try {
			$stdout = stream_get_contents( $worker['stdout'] );
			$stderr = stream_get_contents( $worker['stderr'] );
		} finally {
			self::close_handle( $worker['stdout'] );
			self::close_handle( $worker['stderr'] );
		}
		$exit = proc_close( $worker['process'] );
		self::assertIsString( $stdout );
		self::assertIsString( $stderr );

		return array(
			'exit'   => $exit,
			'stdout' => $stdout,
			'stderr' => $stderr,
		);
	}

	/**
	 * Spawn $count concurrent workers and collect each worker's exit status and output.
	 *
	 * @return list<array{exit: int, stdout: string, stderr: string}>
	 */
	private function run_workers( int $count, string $body, bool $pass_worker_id = false ): array {
		$workers = array();
		for ( $worker_id = 1; $worker_id <= $count; ++$worker_id ) {
			$workers[] = $this->spawn_worker( $body, $pass_worker_id ? array( (string) $worker_id ) : array() );
		}

		$results = array();
		foreach ( $workers as $worker ) {
			$results[] = self::finish_worker( $worker );
		}

		return $results;
	}

	/**
	 * Hold LOCK_EX on the capture file while a ready worker blocks, run $while_locked, then release and collect.
	 *
	 * @param callable(): void $while_locked
	 * @return array{exit: int, stdout: string, stderr: string}
	 */
	private function run_locked_race( string $worker_body, callable $while_locked ): array {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Hold an exclusive flock on the isolated capture fixture to drive concurrent-unlink lock races deterministically.
		$holder = fopen( $this->capture_path, 'r+b' );
		self::assertIsResource( $holder );
		self::assertTrue( flock( $holder, LOCK_EX ) );

		$worker = null;
		try {
			try {
				$worker = $this->spawn_worker( $worker_body, array(), true );
				usleep( 50000 );
				$while_locked();
			} finally {
				flock( $holder, LOCK_UN );
				self::close_handle( $holder );
			}
		} catch ( Throwable $failure ) {
			if ( null !== $worker ) {
				self::finish_worker( $worker );
			}
			throw $failure;
		}

		return self::finish_worker( $worker );
	}

	/** @param array{exit: int, stdout: string, stderr: string} $result */
	private static function assert_clean_worker_result(
		array $result,
		int $expected_exit = 0,
		?string $expected_stdout = '',
		string $message = ''
	): void {
		self::assertSame( $expected_exit, $result['exit'], '' !== $message ? $message : $result['stderr'] );
		self::assertSame( '', $result['stderr'], $message );
		if ( null !== $expected_stdout ) {
			self::assertSame( $expected_stdout, $result['stdout'], $message );
		}
	}

	/** @param list<array{exit: int, stdout: string, stderr: string}> $results */
	private static function assert_single_winner_workers( array $results ): void {
		$winners = 0;
		foreach ( $results as $result ) {
			self::assertSame( '', $result['stdout'] );
			self::assertSame( '', $result['stderr'] );
			self::assertContains( $result['exit'], array( 0, 1 ) );
			$winners += 0 === $result['exit'] ? 1 : 0;
		}
		self::assertSame( 1, $winners );
	}

	private function seed_symlink( string $link_path ): void {
		$target = $this->directory . '/link-target';
		self::write_bytes( $target, 'foreign' );
		self::assertTrue( symlink( $target, $link_path ) );
	}

	private static function assert_malformed_capture_refused( TemporaryDebugCapture $capture, string $context ): void {
		self::assertSame( 'malformed', $capture->snapshot()['state'], $context );
		self::assertFalse( $capture->append( 'sample refused', 5 ), $context );
		self::assert_mutation_refused( static fn(): array => $capture->start() );
		self::assert_mutation_refused( static fn(): bool => $capture->delete() );
		self::assert_mutation_refused( static fn() => $capture->assert_managed_storage_deletable() );
		self::assert_mutation_refused( static fn() => $capture->delete_managed_storage() );
	}

	private static function assert_mutation_refused( callable $operation ): void {
		self::assert_throws( RuntimeException::class, $operation, 'Expected an unsafe capture mutation to be refused.' );
	}

	private static function set_mode( string $path, int $mode ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Control isolated fixture permissions without WordPress filesystem bootstrap.
		self::assertTrue( chmod( $path, $mode ) );
	}

	private static function unlink_path( string $path ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Native I/O removes isolated fixture files without requiring WordPress filesystem bootstrap.
		self::assertTrue( unlink( $path ) );
	}

	private static function read_bytes( string $path ): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Native I/O reads isolated fixture bytes without WordPress filesystem bootstrap.
		$bytes = file_get_contents( $path );
		self::assertIsString( $bytes );

		return $bytes;
	}

	private static function write_bytes( string $path, string $bytes ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Native I/O writes isolated fixture bytes without WordPress filesystem bootstrap.
		self::assertNotFalse( file_put_contents( $path, $bytes ) );
	}

	/** @param resource $handle */
	private static function close_handle( $handle ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close isolated fixture lock handles and subprocess pipes.
		fclose( $handle );
	}
}
