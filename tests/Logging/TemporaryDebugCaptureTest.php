<?php
/**
 * Unit and concurrency tests for TemporaryDebugCapture file locking and failure handling.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Tests\Logging;

// Direct local filesystem operations are the behavior under test.

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RAN\Logging\TemporaryDebugCapture;
use RuntimeException;


#[CoversClass( TemporaryDebugCapture::class )]
final class TemporaryDebugCaptureTest extends TestCase {

	private string $directory;
	private string $secrets_path;
	private string $capture_path;
	private int $now;

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		$this->directory    = sys_get_temp_dir() . '/ran-booster-debug-' . bin2hex( random_bytes( 8 ) );
		$this->secrets_path = $this->directory . '/custom-secrets.php';
		$this->capture_path = $this->directory . '/ran-booster-debug.php';
		$this->now          = strtotime( '2026-07-23T12:00:00Z' );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Native I/O controls the isolated test fixture without requiring WordPress filesystem bootstrap.
		self::assertTrue( mkdir( $this->directory, 0700 ) );
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
		if ( is_dir( $this->directory ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Restore directory writability before cleaning the isolated fixture.
			chmod( $this->directory, 0700 );
		}
		foreach (
			array(
				$this->capture_path,
				$this->capture_path . '.lock',
				$this->directory . '/link-target',
			) as $path
		) {
			if ( is_link( $path ) || is_file( $path ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Native I/O controls the isolated test fixture without requiring WordPress filesystem bootstrap.
				unlink( $path );
			}
		}

		if ( is_dir( $this->directory ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Native I/O controls the isolated test fixture without requiring WordPress filesystem bootstrap.
			rmdir( $this->directory );
		}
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
		self::assertSame( 400, count( $capture->snapshot()['entries'] ) );
		self::assertNotContains( gmdate( 'Y-m-d\TH:i:s\Z', $future ), array_column( $capture->snapshot()['entries'], 'at' ) );
		$this->now += 5;
		self::assertTrue( $capture->append( 'accepted early sample after rollback eviction', 5 ) );
		self::assertLessThan( $future, $this->now );
		$this->now = $future;
		for ( $index = 0; $index < 401; ++$index ) {
			self::assertTrue( $capture->append( 'ordinary eviction' ) );
		}
		self::assertSame( 400, count( $capture->snapshot()['entries'] ) );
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
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reorder actual owned records to exercise the public append boundary against a historical out-of-order file.
		$bytes = file_get_contents( $this->capture_path );
		self::assertIsString( $bytes );
		$lines                   = explode( "\n", $bytes );
		[ $lines[2], $lines[3] ] = array( $lines[3], $lines[2] );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Preserve each original timestamp while reordering the isolated capture fixture.
		file_put_contents( $this->capture_path, implode( "\n", $lines ) );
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
		$sample_code = 'require $argv[1]; require dirname($argv[1], 2) . "/tests/Support/WordPressTestStubs.php"; $capture = new \RAN\Logging\TemporaryDebugCapture($argv[2], static fn(): int => (int) $argv[3]); exit($capture->append("concurrent sample", 5) ? 0 : 1);';
		$processes   = array();
		foreach ( range( 1, 4 ) as $unused ) {
			$pipes = array();
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- Independent PHP workers prove cross-process flock serialization on the capture file itself.
			$process = proc_open( array( PHP_BINARY, '-r', $sample_code, dirname( __DIR__, 2 ) . '/vendor/autoload.php', $this->secrets_path, (string) $this->now ), array(), $pipes );
			self::assertIsResource( $process );
			$processes[] = $process;
		}
		$winners = 0;
		foreach ( $processes as $process ) {
			$exit = proc_close( $process );
			self::assertContains( $exit, array( 0, 1 ) );
			$winners += 0 === $exit ? 1 : 0;
		}
		self::assertSame( 1, $winners );
		self::assertCount( 1, $capture->snapshot()['entries'] );
		self::assertFileDoesNotExist( $this->capture_path . '.lock' );

		// 2. Concurrent ordinary appends: all writers succeed without corrupting the JSON document.
		$append_code = 'require $argv[1]; require dirname($argv[1], 2) . "/tests/Support/WordPressTestStubs.php"; $capture = new \RAN\Logging\TemporaryDebugCapture($argv[2], static fn(): int => (int) $argv[3]); exit($capture->append("worker-" . $argv[4]) ? 0 : 1);';
		$workers     = array();
		foreach ( range( 1, 6 ) as $worker_id ) {
			$pipes = array();
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- Independent PHP workers prove concurrent writes never corrupt the capture file.
			$process = proc_open( array( PHP_BINARY, '-r', $append_code, dirname( __DIR__, 2 ) . '/vendor/autoload.php', $this->secrets_path, (string) $this->now, (string) $worker_id ), array(), $pipes );
			self::assertIsResource( $process );
			$workers[] = $process;
		}
		foreach ( $workers as $process ) {
			self::assertSame( 0, proc_close( $process ) );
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
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Hold an exclusive lock on the isolated capture fixture to exercise the concurrent-unlink lock race.
		$holder = fopen( $this->capture_path, 'r+b' );
		self::assertIsResource( $holder );
		self::assertTrue( flock( $holder, LOCK_EX ) );
		$waiter_code = 'require $argv[1]; require dirname($argv[1], 2) . "/tests/Support/WordPressTestStubs.php"; $capture = new \RAN\Logging\TemporaryDebugCapture($argv[2]); fwrite(STDOUT, "ready\n"); fflush(STDOUT); exit($capture->delete() ? 0 : 1);';
		$pipes       = array();
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- Independent PHP worker exercises concurrent delete() against a held lock.
		$waiter = proc_open(
			array( PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'error_reporting=-1', '-r', $waiter_code, dirname( __DIR__, 2 ) . '/vendor/autoload.php', $this->secrets_path ),
			array(
				1 => array( 'pipe', 'w' ),
				2 => array( 'pipe', 'w' ),
			),
			$pipes
		);
		self::assertIsResource( $waiter );
		self::assertSame( "ready\n", fgets( $pipes[1] ) );
		usleep( 50000 );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Unlink the locked capture before releasing LOCK_EX to simulate the winning concurrent delete().
		self::assertTrue( unlink( $this->capture_path ) );
		flock( $holder, LOCK_UN );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close the lock-holder fixture handle.
		fclose( $holder );
		$waiter_stdout = stream_get_contents( $pipes[1] );
		$waiter_stderr = stream_get_contents( $pipes[2] );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close subprocess pipes before proc_close.
		fclose( $pipes[1] );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close subprocess pipes before proc_close.
		fclose( $pipes[2] );
		self::assertSame( 1, proc_close( $waiter ) );
		self::assertSame( '', $waiter_stdout );
		self::assertSame( '', $waiter_stderr );
		self::assertFileDoesNotExist( $this->capture_path );

		// 2. Multi-process racing deletes: exactly one returns true, losers return false with no warnings or exceptions.
		$capture->start();
		$delete_code = 'require $argv[1]; require dirname($argv[1], 2) . "/tests/Support/WordPressTestStubs.php"; $capture = new \RAN\Logging\TemporaryDebugCapture($argv[2]); exit($capture->delete() ? 0 : 1);';
		$workers     = array();
		foreach ( range( 1, 5 ) as $unused ) {
			$worker_pipes = array();
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- Independent PHP workers prove racing deletes are idempotent and warning-free.
			$process = proc_open(
				array( PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'error_reporting=-1', '-r', $delete_code, dirname( __DIR__, 2 ) . '/vendor/autoload.php', $this->secrets_path ),
				array(
					1 => array( 'pipe', 'w' ),
					2 => array( 'pipe', 'w' ),
				),
				$worker_pipes
			);
			self::assertIsResource( $process );
			$workers[] = array( $process, $worker_pipes );
		}
		$deleted_count = 0;
		foreach ( $workers as [ $process, $worker_pipes ] ) {
			$stdout = stream_get_contents( $worker_pipes[1] );
			$stderr = stream_get_contents( $worker_pipes[2] );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close subprocess pipes before proc_close.
			fclose( $worker_pipes[1] );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close subprocess pipes before proc_close.
			fclose( $worker_pipes[2] );
			$exit = proc_close( $process );
			self::assertSame( '', $stdout );
			self::assertSame( '', $stderr );
			self::assertContains( $exit, array( 0, 1 ) );
			$deleted_count += 0 === $exit ? 1 : 0;
		}
		self::assertSame( 1, $deleted_count );
		self::assertFileDoesNotExist( $this->capture_path );
		self::assertFileDoesNotExist( $this->capture_path . '.lock' );
	}

	public function test_vanished_inode_replaced_by_new_capture_or_symlink_behaves_safely(): void {
		$autoload = dirname( __DIR__, 2 ) . '/vendor/autoload.php';
		$capture  = $this->capture();

		// 1. delete() waiting on unlinked inode X returns false without deleting recreated inode Y.
		$capture->start();
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Hold LOCK_EX on inode X to reproduce the unlink+recreate lock-wait race deterministically.
		$holder = fopen( $this->capture_path, 'r+b' );
		self::assertIsResource( $holder );
		self::assertTrue( flock( $holder, LOCK_EX ) );
		$delete_waiter = 'require $argv[1]; require dirname($argv[1], 2) . "/tests/Support/WordPressTestStubs.php"; $capture = new \RAN\Logging\TemporaryDebugCapture($argv[2]); fwrite(STDOUT, "ready\n"); fflush(STDOUT); exit($capture->delete() ? 0 : 1);';
		$pipes         = array();
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- Independent worker exercises vanished-inode delete() race.
		$waiter = proc_open(
			array( PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'error_reporting=-1', '-r', $delete_waiter, $autoload, $this->secrets_path ),
			array(
				1 => array( 'pipe', 'w' ),
				2 => array( 'pipe', 'w' ),
			),
			$pipes
		);
		self::assertIsResource( $waiter );
		self::assertSame( "ready\n", fgets( $pipes[1] ) );
		usleep( 50000 );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Unlink inode X while holding LOCK_EX, then recreate inode Y before releasing lock.
		self::assertTrue( unlink( $this->capture_path ) );
		$capture->start();
		self::assertTrue( $capture->append( '[ran-booster] survivor' ) );
		flock( $holder, LOCK_UN );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Release held inode X handle.
		fclose( $holder );
		$stdout = stream_get_contents( $pipes[1] );
		$stderr = stream_get_contents( $pipes[2] );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close worker pipes.
		fclose( $pipes[1] );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close worker pipes.
		fclose( $pipes[2] );
		self::assertSame( 1, proc_close( $waiter ) );
		self::assertSame( '', $stdout );
		self::assertSame( '', $stderr );
		$survivor = $capture->snapshot();
		self::assertSame( 'active', $survivor['state'] );
		self::assertCount( 1, $survivor['entries'] );
		self::assertSame( '[ran-booster] survivor', $survivor['entries'][0]['line'] );

		// 2. stop() waiting on unlinked inode X returns inactive without stopping recreated inode Y.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Hold LOCK_EX on inode X to exercise stop() across unlink+recreate.
		$holder = fopen( $this->capture_path, 'r+b' );
		self::assertIsResource( $holder );
		self::assertTrue( flock( $holder, LOCK_EX ) );
		$stop_waiter = 'require $argv[1]; require dirname($argv[1], 2) . "/tests/Support/WordPressTestStubs.php"; $capture = new \RAN\Logging\TemporaryDebugCapture($argv[2], static fn(): int => (int) $argv[3]); fwrite(STDOUT, "ready\n"); fflush(STDOUT); $s = $capture->stop(); fwrite(STDOUT, $s["state"] . "\n");';
		$pipes       = array();
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- Independent worker exercises vanished-inode stop() race.
		$waiter = proc_open(
			array( PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'error_reporting=-1', '-r', $stop_waiter, $autoload, $this->secrets_path, (string) $this->now ),
			array(
				1 => array( 'pipe', 'w' ),
				2 => array( 'pipe', 'w' ),
			),
			$pipes
		);
		self::assertIsResource( $waiter );
		self::assertSame( "ready\n", fgets( $pipes[1] ) );
		usleep( 50000 );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Unlink inode X while holding LOCK_EX, then recreate inode Y.
		self::assertTrue( unlink( $this->capture_path ) );
		$capture->start();
		flock( $holder, LOCK_UN );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Release held inode X handle.
		fclose( $holder );
		$state_line = trim( (string) stream_get_contents( $pipes[1] ) );
		$stderr     = stream_get_contents( $pipes[2] );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close worker pipes.
		fclose( $pipes[1] );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close worker pipes.
		fclose( $pipes[2] );
		self::assertSame( 0, proc_close( $waiter ) );
		self::assertSame( '', $stderr );
		self::assertSame( 'inactive', $state_line );
		self::assertSame( 'active', $capture->snapshot()['state'] );

		// 3. start() waiting on unlinked inode X retries cleanly onto recreated inode Y.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Hold LOCK_EX on inode X to exercise start() retry across unlink+recreate.
		$holder = fopen( $this->capture_path, 'r+b' );
		self::assertIsResource( $holder );
		self::assertTrue( flock( $holder, LOCK_EX ) );
		$start_waiter = 'require $argv[1]; require dirname($argv[1], 2) . "/tests/Support/WordPressTestStubs.php"; $capture = new \RAN\Logging\TemporaryDebugCapture($argv[2], static fn(): int => (int) $argv[3]); fwrite(STDOUT, "ready\n"); fflush(STDOUT); $s = $capture->start(); fwrite(STDOUT, $s["state"] . "\n");';
		$pipes        = array();
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- Independent worker exercises vanished-inode start() retry.
		$waiter = proc_open(
			array( PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'error_reporting=-1', '-r', $start_waiter, $autoload, $this->secrets_path, (string) $this->now ),
			array(
				1 => array( 'pipe', 'w' ),
				2 => array( 'pipe', 'w' ),
			),
			$pipes
		);
		self::assertIsResource( $waiter );
		self::assertSame( "ready\n", fgets( $pipes[1] ) );
		usleep( 50000 );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Unlink inode X while holding LOCK_EX, then recreate inode Y.
		self::assertTrue( unlink( $this->capture_path ) );
		$capture->start();
		flock( $holder, LOCK_UN );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Release held inode X handle.
		fclose( $holder );
		$state_line = trim( (string) stream_get_contents( $pipes[1] ) );
		$stderr     = stream_get_contents( $pipes[2] );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close worker pipes.
		fclose( $pipes[1] );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close worker pipes.
		fclose( $pipes[2] );
		self::assertSame( 0, proc_close( $waiter ) );
		self::assertSame( '', $stderr );
		self::assertSame( 'active', $state_line );

		// 4. Symlink replacement while waiting on unlinked inode X is still refused by delete(), start(), and stop().
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Seed symlink target outside capture path.
		file_put_contents( $this->directory . '/link-target', 'foreign' );
		foreach ( array( 'delete', 'start', 'stop' ) as $method ) {
			if ( is_link( $this->capture_path ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Reset fixture before next symlink race case.
				unlink( $this->capture_path );
			}
			$capture->start();
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Hold LOCK_EX on inode X before replacing path with symlink.
			$holder = fopen( $this->capture_path, 'r+b' );
			self::assertIsResource( $holder );
			self::assertTrue( flock( $holder, LOCK_EX ) );
			$symlink_waiter = sprintf(
				'require $argv[1]; require dirname($argv[1], 2) . "/tests/Support/WordPressTestStubs.php"; $capture = new \RAN\Logging\TemporaryDebugCapture($argv[2], static fn(): int => (int) $argv[3]); fwrite(STDOUT, "ready\n"); fflush(STDOUT); try { $capture->%s(); exit(0); } catch (\RuntimeException $e) { fwrite(STDOUT, $e->getMessage()); exit(2); }',
				$method
			);
			$pipes          = array();
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- Independent worker proves symlink replacement is still rejected even when nlink === 0.
			$waiter = proc_open(
				array( PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'error_reporting=-1', '-r', $symlink_waiter, $autoload, $this->secrets_path, (string) $this->now ),
				array(
					1 => array( 'pipe', 'w' ),
					2 => array( 'pipe', 'w' ),
				),
				$pipes
			);
			self::assertIsResource( $waiter );
			self::assertSame( "ready\n", fgets( $pipes[1] ) );
			usleep( 50000 );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Replace unlinked capture with a symlink before unlocking.
			self::assertTrue( unlink( $this->capture_path ) );
			self::assertTrue( symlink( $this->directory . '/link-target', $this->capture_path ) );
			flock( $holder, LOCK_UN );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Release held inode X handle.
			fclose( $holder );
			$message = trim( (string) stream_get_contents( $pipes[1] ) );
			$stderr  = stream_get_contents( $pipes[2] );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close worker pipes.
			fclose( $pipes[1] );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close worker pipes.
			fclose( $pipes[2] );
			self::assertSame( 2, proc_close( $waiter ), $method );
			self::assertSame( '', $stderr, $method );
			self::assertStringContainsString( 'invalid Booster debug capture', $message, $method );
			self::assertTrue( is_link( $this->capture_path ), $method );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove symlink fixture after assertions.
		unlink( $this->capture_path );
	}

	public function test_concurrent_start_delete_and_append_stress_never_throws(): void {
		$autoload = dirname( __DIR__, 2 ) . '/vendor/autoload.php';
		$capture  = $this->capture();
		$capture->start();

		$stress_code = 'require $argv[1]; require dirname($argv[1], 2) . "/tests/Support/WordPressTestStubs.php"; $capture = new \RAN\Logging\TemporaryDebugCapture($argv[2], static fn(): int => (int) $argv[3]); $id = (int) $argv[4]; for ($i = 0; $i < 40; ++$i) { $op = ($id + $i) % 5; if (0 === $op) { $capture->start(); } elseif (1 === $op) { $capture->delete(); } elseif (2 === $op) { $capture->append("stress-" . $id . "-" . $i); } elseif (3 === $op) { $capture->stop(); } else { $s = $capture->snapshot(); if (!in_array($s["state"], array("active", "retained", "inactive"), true)) { fwrite(STDERR, "unexpected-state:" . $s["state"] . "\n"); exit(3); } } } exit(0);';
		$workers     = array();
		foreach ( range( 1, 8 ) as $worker_id ) {
			$pipes = array();
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- 8-process mixed start/delete/append/stop/snapshot stress test with errors directed to stderr.
			$process = proc_open(
				array( PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'error_reporting=-1', '-r', $stress_code, $autoload, $this->secrets_path, (string) $this->now, (string) $worker_id ),
				array(
					1 => array( 'pipe', 'w' ),
					2 => array( 'pipe', 'w' ),
				),
				$pipes
			);
			self::assertIsResource( $process );
			$workers[] = array( $process, $pipes );
		}
		foreach ( $workers as [ $process, $pipes ] ) {
			$stdout = stream_get_contents( $pipes[1] );
			$stderr = stream_get_contents( $pipes[2] );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close worker pipes before proc_close.
			fclose( $pipes[1] );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close worker pipes before proc_close.
			fclose( $pipes[2] );
			self::assertSame( 0, proc_close( $process ), (string) $stderr );
			self::assertSame( '', $stdout );
			self::assertSame( '', $stderr );
		}
		self::assertContains( $capture->snapshot()['state'], array( 'active', 'retained', 'inactive' ) );
		self::assertFileDoesNotExist( $this->capture_path . '.lock' );
		self::assertSame( array(), glob( $this->directory . '/.ran-booster-debug-*' ) );
	}

	public function test_stop_handles_delayed_initialization_race_and_start_never_publishes_zero_byte_file(): void {
		$autoload = dirname( __DIR__, 2 ) . '/vendor/autoload.php';
		$capture  = $this->capture();

		// 1. Deterministic repro of the >2ms empty-file initialization race in stop():
		// seed an empty capture file, start stop() in a child worker, wait 4ms before
		// initializing it via start(), and verify stop() transitions cleanly to retained.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Seed a 0-byte file to reproduce a writer preempted between creation and initialization.
		file_put_contents( $this->capture_path, '' );
		$stop_worker = 'require $argv[1]; require dirname($argv[1], 2) . "/tests/Support/WordPressTestStubs.php"; $capture = new \RAN\Logging\TemporaryDebugCapture($argv[2], static fn(): int => (int) $argv[3]); fwrite(STDOUT, "ready\n"); fflush(STDOUT); $s = $capture->stop(); fwrite(STDOUT, $s["state"] . "\n");';
		$pipes       = array();
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- Independent worker reproduces the stop() race against a delayed file initialization.
		$waiter = proc_open(
			array( PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'error_reporting=-1', '-r', $stop_worker, $autoload, $this->secrets_path, (string) $this->now ),
			array(
				1 => array( 'pipe', 'w' ),
				2 => array( 'pipe', 'w' ),
			),
			$pipes
		);
		self::assertIsResource( $waiter );
		self::assertSame( "ready\n", fgets( $pipes[1] ) );
		usleep( 4000 );
		$capture->start();
		$state_line = trim( (string) stream_get_contents( $pipes[1] ) );
		$stderr     = stream_get_contents( $pipes[2] );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close worker pipes before proc_close.
		fclose( $pipes[1] );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close worker pipes before proc_close.
		fclose( $pipes[2] );
		self::assertSame( 0, proc_close( $waiter ), (string) $stderr );
		self::assertSame( '', $stderr );
		self::assertSame( 'retained', $state_line );
		self::assertSame( 'retained', $capture->snapshot()['state'] );

		// 2. A genuinely persisted empty 0-byte capture still fails closed in stop().
		self::assertTrue( $capture->delete() );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Seed a persisted empty capture with no concurrent writer.
		file_put_contents( $this->capture_path, '' );
		try {
			$capture->stop();
			self::fail( 'Expected stop() to reject a persisted empty capture file.' );
		} catch ( RuntimeException $exception ) {
			self::assertSame( 'The Booster debug capture guard is invalid.', $exception->getMessage() );
		}
		self::assertTrue( $capture->delete() );

		// 3. Repeated concurrent delete()+start() cycles never expose a 0-byte file to locked readers or stop()/snapshot().
		$observer_code = 'require $argv[1]; require dirname($argv[1], 2) . "/tests/Support/WordPressTestStubs.php"; $path = $argv[2]; $capture = new \RAN\Logging\TemporaryDebugCapture($argv[3], static fn(): int => (int) $argv[4]); fwrite(STDOUT, "ready\n"); fflush(STDOUT); $deadline = microtime(true) + 0.4; while (microtime(true) < $deadline) { $h = @fopen($path, "rb"); if (is_resource($h)) { if (flock($h, LOCK_SH)) { $st = fstat($h); if (is_array($st) && $st["nlink"] > 0 && 0 === $st["size"]) { flock($h, LOCK_UN); fclose($h); fwrite(STDERR, "observed-zero-byte-capture\n"); exit(4); } flock($h, LOCK_UN); } fclose($h); } $s = $capture->snapshot(); if (!in_array($s["state"], array("active", "retained", "inactive"), true)) { fwrite(STDERR, "unexpected-state:" . $s["state"] . "\n"); exit(3); } $capture->stop(); } exit(0);';
		$pipes         = array();
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- Independent observer verifies start() never exposes a 0-byte file at the capture path.
		$observer = proc_open(
			array( PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'error_reporting=-1', '-r', $observer_code, $autoload, $this->capture_path, $this->secrets_path, (string) $this->now ),
			array(
				1 => array( 'pipe', 'w' ),
				2 => array( 'pipe', 'w' ),
			),
			$pipes
		);
		self::assertIsResource( $observer );
		self::assertSame( "ready\n", fgets( $pipes[1] ) );
		for ( $cycle = 0; $cycle < 80; ++$cycle ) {
			$capture->delete();
			$capture->start();
		}
		$observer_stdout = stream_get_contents( $pipes[1] );
		$observer_stderr = stream_get_contents( $pipes[2] );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close observer pipes before proc_close.
		fclose( $pipes[1] );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close observer pipes before proc_close.
		fclose( $pipes[2] );
		self::assertSame( 0, proc_close( $observer ), (string) $observer_stderr );
		self::assertSame( '', $observer_stdout );
		self::assertSame( '', $observer_stderr );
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
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Verify preflight and uninstall/delete agree on read-only owned capture files.
			self::assertTrue( chmod( $this->capture_path, 0400 ) );

			$capture->assert_managed_storage_deletable();
			$capture->delete_managed_storage();
			self::assertFileDoesNotExist( $this->capture_path );

			$capture->start();
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Verify explicit delete() also removes read-only owned capture files without warnings.
			self::assertTrue( chmod( $this->capture_path, 0400 ) );
			self::assertFalse( $capture->append( '[ran-booster] attempt finished {"attempt_id":1}' ) );
			self::assertTrue( $capture->delete() );
			self::assertFileDoesNotExist( $this->capture_path );
		} finally {
			restore_error_handler();
		}
		self::assertSame( array(), $warnings );
	}

	public function test_crash_truncated_and_empty_capture_can_be_deleted_restarted_and_uninstalled(): void {
		$cases = array(
			'empty 0-byte file'     => '',
			'partial exit guard'    => '<?php ex',
			'guard without newline' => '<?php exit; ?>',
			'header only'           => "<?php exit; ?>\n",
			'truncated metadata'    => "<?php exit; ?>\n{\"owner\":\"ran-boost",
			'truncated entry'       => "<?php exit; ?>\n{\"owner\":\"ran-booster\",\"format\":1,\"active_until\":\"2026-07-23T13:00:00Z\",\"expires_at\":\"2026-07-24T13:00:00Z\"}\n{\"at\":\"2026-07-23T12:00:00Z\",\"line\":\"trunc",
		);
		foreach ( $cases as $label => $corrupt_bytes ) {
			$capture = $this->capture();
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Seed a crash-truncated capture fixture.
			file_put_contents( $this->capture_path, $corrupt_bytes );

			self::assertSame( 'malformed', $capture->snapshot()['state'], $label );
			self::assertFalse( $capture->append( '[ran-booster] ignored' ), $label );
			$this->assert_mutation_refused( static fn(): array => $capture->stop() );

			// Uninstall preflight and deletion must succeed cleanly.
			$capture->assert_managed_storage_deletable();
			$capture->delete_managed_storage();
			self::assertFileDoesNotExist( $this->capture_path, $label );

			// Explicit delete() must also remove the crash-truncated file.
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Re-seed the crash-truncated capture fixture.
			file_put_contents( $this->capture_path, $corrupt_bytes );
			self::assertTrue( $capture->delete(), $label );
			self::assertFileDoesNotExist( $this->capture_path, $label );

			// Restarting via start() must cleanly replace the crash-truncated file.
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Re-seed the crash-truncated capture fixture.
			file_put_contents( $this->capture_path, $corrupt_bytes );
			$restarted = $capture->start();
			self::assertSame( 'active', $restarted['state'], $label );
			self::assertSame( array(), $restarted['entries'], $label );
			self::assertTrue( $capture->delete(), $label );
		}
	}

	public function test_capture_uses_fixed_sibling_without_lock_file_and_supports_complete_lifecycle(): void {
		$capture = $this->capture();

		self::assertSame( 'inactive', $capture->snapshot()['state'] );

		$started = $capture->start();

		self::assertSame( 'active', $started['state'] );
		self::assertSame( '2026-07-23T13:00:00Z', $started['active_until'] );
		self::assertSame( '2026-07-24T13:00:00Z', $started['expires_at'] );
		self::assertFileDoesNotExist( $this->capture_path . '.lock' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Native I/O controls the isolated test fixture without requiring WordPress filesystem bootstrap.
		$bytes = file_get_contents( $this->capture_path );
		self::assertIsString( $bytes );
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
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Exercise ACL/shared-host directory permissions.
		chmod( $this->directory, 0755 );
		$capture = $this->capture();
		$capture->start();
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Exercise non-0600 file permissions.
		chmod( $this->capture_path, 0644 );

		self::assertSame( 'active', $capture->snapshot()['state'] );
		self::assertTrue( $capture->append( '[ran-booster] relaxed mode' ) );
		self::assertCount( 1, $capture->snapshot()['entries'] );
	}

	public function test_managed_storage_deletion_removes_owned_capture_and_legacy_lock_idempotently(): void {
		$capture = $this->capture();
		$capture->start();
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Seed a legacy lock file from an earlier version.
		file_put_contents( $this->capture_path . '.lock', '' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Native I/O controls the isolated test fixture without requiring WordPress filesystem bootstrap.
		$contents = file_get_contents( $this->capture_path );

		$capture->assert_managed_storage_deletable();
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Native I/O controls the isolated test fixture without requiring WordPress filesystem bootstrap.
		self::assertSame( $contents, file_get_contents( $this->capture_path ) );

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
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Native I/O controls the isolated test fixture without requiring WordPress filesystem bootstrap.
		file_put_contents( $this->capture_path, "<?php exit; ?>\n{\"owner\":\"someone-else\"}\n" );

		$this->assert_mutation_refused(
			static function () use ( $capture ): void {
				$capture->delete_managed_storage();
			}
		);
		self::assertFileExists( $this->capture_path );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Native I/O controls the isolated test fixture without requiring WordPress filesystem bootstrap.
		unlink( $this->capture_path );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Native I/O controls the isolated test fixture without requiring WordPress filesystem bootstrap.
		file_put_contents( $this->directory . '/link-target', 'foreign' );
		symlink( $this->directory . '/link-target', $this->capture_path . '.lock' );
		$this->assert_mutation_refused(
			static function () use ( $capture ): void {
				$capture->delete_managed_storage();
			}
		);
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

	public function test_legacy_active_capture_is_rejected_without_mutation(): void {
		$this->assert_legacy_metadata_rejected( null );
	}

	public function test_legacy_stopped_capture_is_rejected_without_mutation(): void {
		$this->assert_legacy_metadata_rejected( '2026-07-23T11:30:00Z' );
	}

	private function assert_legacy_metadata_rejected( ?string $stopped_at ): void {
		$metadata = array(
			'owner'        => 'ran-booster',
			'format'       => 1,
			'started_at'   => '2026-07-23T11:00:00Z',
			'active_until' => '2026-07-23T13:00:00Z',
			'stopped_at'   => $stopped_at,
			'expires_at'   => '2026-07-24T13:00:00Z',
		);
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Native JSON encodes the isolated fixture without requiring WordPress bootstrap.
		$contents = "<?php exit; ?>\n" . json_encode( $metadata ) . "\n";
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Native I/O controls the isolated test fixture without requiring WordPress filesystem bootstrap.
		file_put_contents( $this->capture_path, $contents );

		$capture = $this->capture();
		self::assertSame( 'malformed', $capture->snapshot()['state'] );
		self::assertFalse( $capture->append( 'sample refused', 5 ) );
		self::assertFalse( $capture->append( '[ran-booster] refused' ) );
		$this->assert_mutation_refused( static fn(): array => $capture->start() );
		$this->assert_mutation_refused( static fn(): array => $capture->stop() );
		$this->assert_mutation_refused( static fn(): bool => $capture->delete() );
		$this->assert_mutation_refused(
			static function () use ( $capture ): void {
				$capture->delete_managed_storage();
			}
		);
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Native I/O controls the isolated test fixture without requiring WordPress filesystem bootstrap.
		self::assertSame( $contents, file_get_contents( $this->capture_path ) );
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

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Native I/O controls the isolated test fixture without requiring WordPress filesystem bootstrap.
		$bytes = file_get_contents( $this->capture_path );
		self::assertIsString( $bytes );
		$lines = explode( "\n", $bytes );
		array_shift( $lines );
		array_shift( $lines );
		foreach ( array_filter( $lines, static fn( string $line ): bool => '' !== $line ) as $line ) {
			self::assertLessThanOrEqual( 4096, strlen( $line ) );
		}
	}

	public function test_foreign_malformed_and_symlinked_files_are_never_overwritten_or_deleted(): void {
		$capture = $this->capture();

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Native I/O controls the isolated test fixture without requiring WordPress filesystem bootstrap.
		file_put_contents( $this->capture_path, "<?php exit; ?>\n{\"owner\":\"someone-else\"}\n" );
		self::assertSame( 'malformed', $capture->snapshot()['state'] );
		self::assertFalse( $capture->append( 'sample refused', 5 ) );
		$this->assert_mutation_refused( static fn(): array => $capture->start() );
		$this->assert_mutation_refused( static fn(): bool => $capture->delete() );
		self::assertFileExists( $this->capture_path );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Native I/O controls the isolated test fixture without requiring WordPress filesystem bootstrap.
		unlink( $this->capture_path );
		foreach ( array( '<?php echo 1;', 'hello', "not-a-capture\n" ) as $foreign_bytes ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Native I/O controls the isolated test fixture without requiring WordPress filesystem bootstrap.
			file_put_contents( $this->capture_path, $foreign_bytes );
			self::assertSame( 'malformed', $capture->snapshot()['state'], $foreign_bytes );
			self::assertFalse( $capture->append( 'sample refused', 5 ), $foreign_bytes );
			$this->assert_mutation_refused( static fn(): array => $capture->start() );
			$this->assert_mutation_refused( static fn(): bool => $capture->delete() );
			$this->assert_mutation_refused(
				static function () use ( $capture ): void {
					$capture->assert_managed_storage_deletable();
				}
			);
			$this->assert_mutation_refused(
				static function () use ( $capture ): void {
					$capture->delete_managed_storage();
				}
			);
			self::assertFileExists( $this->capture_path, $foreign_bytes );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Native I/O controls the isolated test fixture without requiring WordPress filesystem bootstrap.
			unlink( $this->capture_path );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Native I/O controls the isolated test fixture without requiring WordPress filesystem bootstrap.
		file_put_contents( $this->directory . '/link-target', 'foreign' );
		symlink( $this->directory . '/link-target', $this->capture_path );
		self::assertSame( 'malformed', $capture->snapshot()['state'] );
		self::assertFalse( $capture->append( 'sample refused', 5 ) );
		$this->assert_mutation_refused( static fn(): array => $capture->start() );
		$this->assert_mutation_refused( static fn(): bool => $capture->delete() );
		self::assertTrue( is_link( $this->capture_path ) );
	}

	public function test_unavailable_location_and_append_failures_are_fail_open(): void {
		$capture = new TemporaryDebugCapture( $this->directory . '/missing/secrets.json' );

		self::assertSame( 'unavailable', $capture->snapshot()['state'] );
		self::assertFalse( $capture->append( 'sample unavailable', 5 ) );
		self::assertFalse( $capture->append( '[ran-booster] ignored' ) );
		$this->assert_mutation_refused( static fn(): array => $capture->start() );

		$available = $this->capture();
		$available->start();
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Make the directory read-only to test unavailable location handling.
		chmod( $this->directory, 0500 );
		self::assertSame( 'unavailable', $available->snapshot()['state'] );
		self::assertFalse( $available->append( 'sample unavailable', 5 ) );
		$this->assert_mutation_refused( static fn(): array => $available->start() );
	}

	private function capture(): TemporaryDebugCapture {
		return new TemporaryDebugCapture(
			$this->secrets_path,
			fn(): int => $this->now
		);
	}

	private function assert_mutation_refused( callable $operation ): void {
		try {
			$operation();
			self::fail( 'Expected an unsafe capture mutation to be refused.' );
		} catch ( RuntimeException ) {
			$this->addToAssertionCount( 1 );
		}
	}
}
