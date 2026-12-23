<?php

declare(strict_types=1);

namespace RAN\Tests\Storage;

require_once __DIR__ . '/DatabaseDropInWpdb.php';
require_once __DIR__ . '/StorageTestMysqliShims.php';

/**
 * Factory for native-identity \wpdb test doubles with a connected StorageTestMysqli handle.
 */
final class StorageTestWpdb {

	public static function create(): \wpdb {
		$wpdb      = new \wpdb();
		$wpdb->dbh = new StorageTestMysqli( $wpdb );

		return $wpdb;
	}
}
