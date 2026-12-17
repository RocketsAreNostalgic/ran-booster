<?php
/**
 * Process-isolated filesystem shims that emit native path-bearing PHP warnings on configured faults.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Secrets;

/**
 * Determine whether a configured native-warning fault should fire for the given operation and path.
 */
function ran_booster_should_fault_fs_call( string $operation, string $path, string $mode = '' ): bool {
	$fault = $GLOBALS['ran_booster_fs_warn_fault'] ?? null;
	if ( ! is_array( $fault ) || ( $fault['op'] ?? null ) !== $operation ) {
		return false;
	}
	if ( isset( $fault['exact'] ) && is_string( $fault['exact'] ) && $fault['exact'] !== $path ) {
		return false;
	}
	if ( isset( $fault['needle'] ) && is_string( $fault['needle'] ) && ! str_contains( $path, $fault['needle'] ) ) {
		return false;
	}
	if ( isset( $fault['mode'] ) && is_string( $fault['mode'] ) && $fault['mode'] !== $mode ) {
		return false;
	}
	$skip = $fault['skip'] ?? 0;
	if ( is_int( $skip ) && $skip > 0 ) {
		$fault['skip']                        = $skip - 1;
		$GLOBALS['ran_booster_fs_warn_fault'] = $fault;
		return false;
	}
	$limit = $fault['limit'] ?? null;
	if ( is_int( $limit ) ) {
		if ( $limit <= 0 ) {
			return false;
		}
		$fault['limit']                       = $limit - 1;
		$GLOBALS['ran_booster_fs_warn_fault'] = $fault;
	}
	$hits                                = $GLOBALS['ran_booster_fs_warn_hits'] ?? 0;
	$GLOBALS['ran_booster_fs_warn_hits'] = is_int( $hits ) ? $hits + 1 : 1;

	return true;
}

/** @return array<int|string, int>|false */
function lstat( string $filename ): array|false {
	if ( ran_booster_should_fault_fs_call( 'lstat', $filename ) ) {
		return \lstat( $filename . '/.ran-booster-raced-missing' );
	}

	return \lstat( $filename );
}

/** @return resource|false */
function fopen( string $filename, string $mode ) {
	if ( ran_booster_should_fault_fs_call( 'fopen', $filename, $mode ) ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Trigger a genuine native fopen() E_WARNING so @-suppression is proven in the caller.
		return \fopen( $filename . '/.ran-booster-raced-missing/tmp', $mode );
	}

	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Delegate non-faulted native fopen() calls during isolated warning-suppression tests.
	return \fopen( $filename, $mode );
}

function unlink( string $filename ): bool {
	if ( ran_booster_should_fault_fs_call( 'unlink', $filename ) ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Trigger a genuine native unlink() E_WARNING so @-suppression is proven in the caller.
		return \unlink( $filename . '/.ran-booster-raced-missing' );
	}

	// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Delegate non-faulted native unlink() calls during isolated warning-suppression tests.
	return \unlink( $filename );
}

function fileperms( string $filename ): int|false {
	if ( ran_booster_should_fault_fs_call( 'fileperms', $filename ) ) {
		return \fileperms( $filename . '/.ran-booster-raced-missing' );
	}

	return \fileperms( $filename );
}

/** @return array<int|string, int>|false */
function stat( string $filename ): array|false {
	if ( ran_booster_should_fault_fs_call( 'stat', $filename ) ) {
		return \stat( $filename . '/.ran-booster-raced-missing' );
	}

	return \stat( $filename );
}

/** @return list<string>|false */
function scandir( string $directory ): array|false {
	if ( ran_booster_should_fault_fs_call( 'scandir', $directory ) ) {
		return \scandir( $directory . '/.ran-booster-raced-missing' );
	}

	return \scandir( $directory );
}

function chmod( string $filename, int $permissions ): bool {
	if ( ran_booster_should_fault_fs_call( 'chmod', $filename ) ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Trigger a genuine native chmod() E_WARNING so @-suppression is proven in the caller.
		return \chmod( $filename . '/.ran-booster-raced-missing', $permissions );
	}

	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Delegate non-faulted native chmod() calls during isolated warning-suppression tests.
	return \chmod( $filename, $permissions );
}

function rename( string $from, string $to ): bool {
	if ( ran_booster_should_fault_fs_call( 'rename', $from ) ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Trigger a genuine native rename() E_WARNING so @-suppression is proven in the caller.
		return \rename( $from . '/.ran-booster-raced-missing', $to );
	}

	// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Delegate non-faulted native rename() calls during isolated warning-suppression tests.
	return \rename( $from, $to );
}

function file_get_contents( string $filename ): string|false {
	if ( ran_booster_should_fault_fs_call( 'file_get_contents', $filename ) ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Trigger a genuine native file_get_contents() E_WARNING so @-suppression is proven in the caller.
		return \file_get_contents( $filename . '/.ran-booster-raced-missing' );
	}

	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Delegate non-faulted native file_get_contents() calls during isolated warning-suppression tests.
	return \file_get_contents( $filename );
}
