<?php
/**
 * PHPUnit bootstrap.
 *
 * Every test process gets its own temporary directory. Several checkouts can run `composer check` at once on
 * one machine, and fixtures with fixed names under the shared system temporary directory then collide: one run's
 * tearDown removes the files another run is using. The directory is removed when the process ends.
 *
 * On macOS `/var` is a symlink to `/private/var`, so `sys_get_temp_dir()` and `realpath()` of the same
 * directory differ and path-equality assertions fail locally. The per-process directory is created under the
 * canonical base, so the two agree. Linux is unaffected because the two already agree.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

// PHP caches the temp directory on the first sys_get_temp_dir() call, so that call must not happen before
// `putenv()` below. Resolve the base from the environment, then the ini setting, then `/tmp`, without it.
( static function (): void {
	$base = getenv( 'TMPDIR' );
	$base = false === $base || '' === $base ? ini_get( 'sys_temp_dir' ) : $base;
	$base = false === $base || '' === $base ? '/tmp' : $base;
	$base = realpath( $base );
	if ( false === $base ) {
		return;
	}
	$owner     = getmypid();
	$directory = $base . '/ran-booster-tests-' . $owner . '-' . bin2hex( random_bytes( 4 ) );
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create the per-process test directory; no WordPress runtime is loaded here.
	if ( ! mkdir( $directory, 0700 ) ) {
		return;
	}
	putenv( 'TMPDIR=' . $directory ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_putenv -- Isolate the test temp directory; no WordPress runtime is loaded here.
	register_shutdown_function(
		static function () use ( $directory, $owner ): void {
			// A forked child inherits this handler and must not remove the directory its parent is still using.
			if ( getmypid() !== $owner ) {
				return;
			}
			// Only the directory this process created is removed, and links are unlinked, never followed. A directory
			// a fixture left unreadable is skipped and left behind rather than failing the process at exit.
			$entries = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $directory, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST, RecursiveIteratorIterator::CATCH_GET_CHILD );
			foreach ( $entries as $entry ) {
				if ( $entry->isDir() && ! $entry->isLink() ) {
					@chmod( $entry->getPathname(), 0700 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Fixtures may leave unreadable directories; removal is best effort.
					@rmdir( $entry->getPathname() ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove only this process's own directory tree.
				} else {
					@unlink( $entry->getPathname() ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only this process's own directory tree.
				}
			}
			@rmdir( $directory ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove this process's own directory.
		}
	);
} )();

require dirname( __DIR__ ) . '/vendor/autoload.php';

// Unit tests run on a development site unless a test of the package source gate says otherwise.
require __DIR__ . '/Support/PackageSourceGateWordPressFunctions.php';

// Always provide the native \wpdb test double class so \wpdb-extending doubles work in isolated processes too.
require_once __DIR__ . '/Storage/DatabaseDropInWpdb.php';

// Keep bundled ReleaseDownloadTransport deterministic offline without touching live runner DNS (#2242).
require_once __DIR__ . '/Support/pinned-provider-dns-records.php';

// Load canonical global WordPress test stubs for the main PHPUnit process (and PreserveGlobalState(true)
// child processes, which replay parent-included files). PreserveGlobalState(false) isolated processes run via
// PHPUnit stdin ('Standard input code') and stay clean-slate for bootstrap/early-translation tests.
if ( 'Standard input code' !== ( $_SERVER['PHP_SELF'] ?? '' ) ) {
	require_once __DIR__ . '/Support/WPError.php';
	require_once __DIR__ . '/Support/WPHTMLTagProcessor.php';
	require_once __DIR__ . '/Support/WordPressTestStubs.php';
}
