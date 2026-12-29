<?php
/**
 * Database and pinned-session mysqli test doubles for ManagedReleaseStore unit tests.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

// phpcs:ignore Universal.Namespaces.DisallowCurlyBraceSyntax.Forbidden -- Pairs the wpdb double with its namespace-scoped mysqli commit shim.
namespace RAN\Tests\WordPress {

	require_once dirname( __DIR__ ) . '/Storage/DatabaseDropInWpdb.php';

	/** Lightweight mysqli handle double for ManagedReleaseStore pinned-session tests. */
	// phpcs:ignore WordPress.DB.RestrictedClasses.mysql__mysqli -- Test mysqli double lives beside ManagedReleaseStoreDatabase.
	final class ManagedReleaseStoreMysqli extends \mysqli {
		public int $test_thread_id = 41;
		public function __construct( public readonly ManagedReleaseStoreDatabase $owner ) {}
	}

	/** In-memory wpdb double supporting ManagedReleaseStore CAS updates and source-guard queries. */
	// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Test database double stays paired with its mysqli handle double.
	final class ManagedReleaseStoreDatabase extends \wpdb {

		public bool $source_guard_unavailable = false;
		/** @var list<string> */
		public array $executed_queries = array();
		/** @var list<string> */
		public array $prepared_queries = array();
		/** @var list<array<array-key, mixed>> */
		public array $prepared_arguments  = array();
		public int $reads                 = 0;
		public bool $replace_after_update = false;
		/** @var list<array<string, mixed>> Other packages managed from the same repository. */
		public array $repository_others = array();
		/** @var list<array{0: string, 1: array<string, mixed>, 2: array<string, mixed>}> */
		public array $updates = array();
		/** @var array<string, mixed> */
		public $row = array();

		/** @param array<string, mixed> $row */
		public function __construct( array $row ) {
			$this->dbh = new ManagedReleaseStoreMysqli( $this );
			$this->row = array_merge(
				array(
					'adoption_token'         => 'gh:fixture-repository:11111111-1111-4111-8111-111111111111',
					'package_type'           => 1,
					'package'                => 'installed/example.php',
					'provider'               => 'gh',
					'provider_repository_id' => 'fixture-repository',
					'source'                 => 'branch',
					'source_revision'        => 4,
					'source_previous'        => null,
					'source_changed_at'      => null,
					'source_changed_by'      => null,
					'branch'                 => 'main',
					'subdirectory'           => '',
					'deployment_policy'      => 'automatic',
					'release_configuration'  => null,
				),
				$row
			);
		}

		/**
		 * @param string $query
		 * @param mixed  ...$args
		 */
		public function prepare( $query, ...$args ): string {
			$sql                        = (string) $query;
			$this->prepared_queries[]   = $sql;
			$this->prepared_arguments[] = $args;
			return $sql;
		}

		/** @param string $query */
		public function query( $query ): int {
			$this->executed_queries[] = (string) $query;
			return 1;
		}

		/**
		 * @param string|null $query
		 * @param string      $output
		 * @return list<object>|null
		 */
		public function get_results( $query = null, $output = 'OBJECT' ): ?array {
			unset( $output );
			if ( str_contains( (string) $query, 'provider_repository_id' ) ) {
				if ( $this->source_guard_unavailable ) {
					return null;
				}
				$rows = array( (object) array_merge( $this->row, array( 'type' => $this->row['package_type'] ?? null ) ) );
				foreach ( $this->repository_others as $other ) {
					$rows[] = (object) array_merge( $this->row, $other );
				}
				return $rows;
			}
			++$this->reads;
			return array( (object) $this->row );
		}

		/**
		 * @param string                    $table
		 * @param array<string, mixed>      $data
		 * @param array<string, mixed>      $where
		 * @param array<string>|string|null $format
		 * @param array<string>|string|null $where_format
		 */
		public function update( $table, $data, $where, $format = null, $where_format = null ): int {
			unset( $format, $where_format );
			$this->updates[] = array( (string) $table, $data, $where );
			foreach ( $where as $key => $value ) {
				if ( ! array_key_exists( $key, $this->row ) || (string) $this->row[ $key ] !== (string) $value ) {
					return 0;
				}
			}
			$this->row = array_merge( $this->row, $data );
			if ( $this->replace_after_update ) {
				$this->row['adoption_token'] = 'gh:fixture-repository:22222222-2222-4222-8222-222222222222';
			}
			return 1;
		}
	}
}

// phpcs:ignore Universal.Namespaces.OneDeclarationPerFile.MultipleFound, Universal.Namespaces.DisallowCurlyBraceSyntax.Forbidden -- Namespace-scoped mysqli shims exercise RAN\WordPress\ManagedReleaseStore's pinned-session COMMIT path in unit tests.
namespace RAN\WordPress {
	use RAN\Tests\WordPress\ManagedReleaseStoreMysqli;

	if ( ! function_exists( __NAMESPACE__ . '\\mysqli_thread_id' ) ) {
		// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.DB.RestrictedClasses.mysql__mysqli -- Intercepts only ManagedReleaseStoreMysqli doubles; real handles delegate to PHP.
		function mysqli_thread_id( \mysqli $mysql ): int {
			// phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_thread_id -- Delegate non-test handles to PHP.
			return $mysql instanceof ManagedReleaseStoreMysqli ? $mysql->test_thread_id : (int) \mysqli_thread_id( $mysql );
		}
	}

	if ( ! function_exists( __NAMESPACE__ . '\\mysqli_query' ) ) {
		// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.DB.RestrictedClasses.mysql__mysqli -- Intercepts only ManagedReleaseStoreMysqli doubles; real handles delegate to PHP.
		function mysqli_query( \mysqli $mysql, string $query, int $result_mode = MYSQLI_STORE_RESULT ): \mysqli_result|bool {
			if ( $mysql instanceof ManagedReleaseStoreMysqli ) {
				$mysql->owner->query( $query );
				return true;
			}
			// phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_query -- Delegate non-test handles to PHP.
			return \mysqli_query( $mysql, $query, $result_mode );
		}
	}

	if ( ! function_exists( __NAMESPACE__ . '\\mysqli_errno' ) ) {
		// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.DB.RestrictedClasses.mysql__mysqli -- Intercepts only ManagedReleaseStoreMysqli doubles; real handles delegate to PHP.
		function mysqli_errno( \mysqli $mysql ): int {
			// phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_errno -- Delegate non-test handles to PHP.
			return $mysql instanceof ManagedReleaseStoreMysqli ? 0 : \mysqli_errno( $mysql );
		}
	}
}
