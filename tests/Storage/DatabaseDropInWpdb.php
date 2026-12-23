<?php

declare(strict_types=1);

use RAN\Tests\Storage\StorageTestDatabaseBehavior;

require_once __DIR__ . '/StorageTestDatabaseBehavior.php';

if ( ! class_exists( 'wpdb', false ) ) {
	/** Native database double used across unit and isolated drop-in tests. */
	// phpcs:ignore PEAR.NamingConventions.ValidClassName.StartWithCapital, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound -- The native admission check requires WordPress's exact class identity.
	class wpdb {

		use StorageTestDatabaseBehavior {
			query as private storage_query;
		}

		public bool $show_errors  = false;
		public int $num_queries   = 0;
		public string $usermeta   = 'wp_usermeta';
		public string $sitemeta   = 'wp_sitemeta';
		public int $insert_id     = 0;
		public int $rows_affected = 0;
		public mixed $last_result = null;

		/**
		 * @param string $dbuser
		 * @param string $dbpassword
		 * @param string $dbname
		 * @param string $dbhost
		 */
		public function __construct(
			$dbuser = '',
			#[\SensitiveParameter] $dbpassword = '',
			$dbname = '',
			$dbhost = ''
		) {
			unset( $dbuser, $dbpassword, $dbname, $dbhost );
		}

		/**
		 * @param string $query
		 * @return int|false
		 */
		public function query( $query ) {
			return $this->storage_query( $query );
		}

		/**
		 * @param bool $allow_bail
		 * @return bool
		 */
		public function db_connect( $allow_bail = true ) {
			unset( $allow_bail );

			return true;
		}
	}
}
