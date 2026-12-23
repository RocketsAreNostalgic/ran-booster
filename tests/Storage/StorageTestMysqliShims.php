<?php
/**
 * Isolated mysqli handle/result doubles and RAN\Storage namespace shims for storage unit tests.
 *
 * Loaded lazily by StorageTestWpdb so tests/bootstrap.php remains independent of ext-mysqli.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

// phpcs:ignore Universal.Namespaces.OneDeclarationPerFile.MultipleFound, Universal.Namespaces.DisallowCurlyBraceSyntax.Forbidden -- Namespace-scoped mysqli shims stay paired with StorageTestMysqli for pinned-session unit tests.
namespace RAN\Tests\Storage {

	/**
	 * Lightweight mysqli handle double for in-memory StorageTestWpdb session-pinning tests.
	 */
	// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound, WordPress.DB.RestrictedClasses.mysql__mysqli -- Test mysqli double lives beside its storage environment shims.
	final class StorageTestMysqli extends \mysqli {
		public int $test_thread_id     = 41;
		public int $test_affected_rows = 0;

		public function __construct( public readonly \wpdb $owner ) {
		}
	}

	/**
	 * Lightweight mysqli_result double returning associative rows from in-memory query doubles.
	 */
	// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound, WordPress.DB.RestrictedClasses.mysql__mysqli -- Test mysqli_result double lives beside StorageTestMysqli.
	final class StorageTestMysqliResult extends \mysqli_result {
		/** @var list<object> */
		private array $rows;

		/** @param list<object> $rows */
		public function __construct( array $rows ) {
			$this->rows = array_values( $rows );
		}

		// phpcs:ignore Universal.NamingConventions.NoReservedKeywordParameterNames.classFound -- Preserves mysqli_result::fetch_object() signature.
		public function fetch_object( string $class = 'stdClass', array $constructor_args = array() ): ?object {
			unset( $constructor_args );
			$row = array_shift( $this->rows );
			if ( null === $row || ! $row instanceof $class ) {
				return null;
			}

			return $row;
		}

		/** @return list<array<string, mixed>> */
		public function fetch_all( int $mode = MYSQLI_NUM ): array {
			unset( $mode );
			$rows       = $this->rows;
			$this->rows = array();

			return array_map( static fn ( object $row ): array => get_object_vars( $row ), $rows );
		}

		public function free(): void {
			$this->rows = array();
		}
	}
}

// phpcs:ignore Universal.Namespaces.OneDeclarationPerFile.MultipleFound, Universal.Namespaces.DisallowCurlyBraceSyntax.Forbidden -- Namespace-scoped mysqli shims exercise RAN\Storage's real pinned-session path in unit tests.
namespace RAN\Storage {
	use RAN\Tests\Storage\StorageTestMysqli;
	use RAN\Tests\Storage\StorageTestMysqliResult;

	if ( ! function_exists( __NAMESPACE__ . '\\mysqli_thread_id' ) ) {
		// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.DB.RestrictedClasses.mysql__mysqli -- Namespace-scoped mysqli shims stay paired with StorageTestMysqli; real mysqli handles delegate to PHP.
		function mysqli_thread_id( \mysqli $mysql ): int {
			if ( $mysql instanceof StorageTestMysqli ) {
				return $mysql->test_thread_id;
			}

			// phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_thread_id -- Delegate non-test handles to PHP.
			return (int) \mysqli_thread_id( $mysql );
		}
	}

	if ( ! function_exists( __NAMESPACE__ . '\\mysqli_query' ) ) {
		// phpcs:ignore WordPress.DB.RestrictedClasses.mysql__mysqli -- Intercepts only StorageTestMysqli test doubles; real mysqli handles delegate to PHP.
		function mysqli_query( \mysqli $mysql, string $query, int $result_mode = MYSQLI_STORE_RESULT ): \mysqli_result|bool {
			if ( $mysql instanceof StorageTestMysqli ) {
				$owner      = $mysql->owner;
				$last_error = $owner->last_error;
				$previous   = $owner->suppress_errors( true );
				try {
					$owner->last_error = '';
					if ( 1 === preg_match( '/^\s*SELECT\b/i', $query ) ) {
						$rows = $owner->get_results( $query );
						if ( '' !== trim( $owner->last_error ) || ! is_array( $rows ) ) {
							return false;
						}

						return new StorageTestMysqliResult( array_values( array_filter( $rows, is_object( ... ) ) ) );
					}
					$result = $owner->query( $query );
					if ( false === $result || '' !== trim( $owner->last_error ) ) {
						$mysql->test_affected_rows = 0;

						return false;
					}
					$mysql->test_affected_rows = is_int( $result ) ? $result : 0;

					return true;
				} finally {
					$owner->last_error = $last_error;
					$owner->suppress_errors( $previous );
				}
			}

			// phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_query -- Delegate non-test handles to PHP.
			return \mysqli_query( $mysql, $query, $result_mode );
		}
	}

	if ( ! function_exists( __NAMESPACE__ . '\\mysqli_affected_rows' ) ) {
		// phpcs:ignore WordPress.DB.RestrictedClasses.mysql__mysqli -- Intercepts only StorageTestMysqli test doubles; real mysqli handles delegate to PHP.
		function mysqli_affected_rows( \mysqli $mysql ): int|string {
			if ( $mysql instanceof StorageTestMysqli ) {
				return $mysql->test_affected_rows;
			}

			// phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_affected_rows -- Delegate non-test handles to PHP.
			return \mysqli_affected_rows( $mysql );
		}
	}
}
