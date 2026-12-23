<?php

/** @var list<string> $args Arguments injected by WP-CLI eval-file. */

// Concurrent participant for the compact webhook-attempt admission proof.

use RAN\Deployment\DeploymentPolicy;
use RAN\Deployment\DeploymentRequest;

[$ran_booster_label, $ran_booster_run_id, $ran_booster_ready_marker, $ran_booster_release_marker, $ran_booster_result_marker] = array_pad( $args, 5, '' );
if ( ! in_array( $ran_booster_label, array( 'a', 'b' ), true ) || preg_match( '/^[a-f0-9]{24}$/D', $ran_booster_run_id ) !== 1 ) {
	throw new RuntimeException( 'The delivery-intake race arguments are invalid.' );
}
// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolated fixture deliberately controls this WordPress global to exercise the real runtime boundary.
foreach ( array( $ran_booster_ready_marker, $ran_booster_release_marker, $ran_booster_result_marker ) as $path ) {
	if ( ! is_string( $path ) || ! str_starts_with( $path, sys_get_temp_dir() . DIRECTORY_SEPARATOR ) ) {
		throw new RuntimeException( 'A delivery-intake marker path is invalid.' );
	}
}

$ran_booster_provider    = 'fixture-provider';
$ran_booster_delivery_id = 'delivery-intake-race-' . $ran_booster_run_id;
$ran_booster_digest      = hash( 'sha256', 'authenticated-body-' . $ran_booster_run_id );
$ran_booster_slug        = 'fixture-' . $ran_booster_run_id;
global $wpdb;
$ran_booster_identifier = $ran_booster_slug . '/fixture.php';
$ran_booster_token      = $wpdb->get_var( $wpdb->prepare( 'SELECT adoption_token FROM %i WHERE package_type = 1 AND package = %s AND CAST(package AS BINARY) = CAST(%s AS BINARY)', ran_booster_table_name(), $ran_booster_identifier, $ran_booster_identifier ) );
$ran_booster_request    = new DeploymentRequest(
	'group/subgroup/package-' . $ran_booster_run_id,
	'race-credential',
	true,
	'main',
	$ran_booster_slug,
	null,
	DeploymentPolicy::AUTOMATIC,
	null,
	installed_identifier: $ran_booster_identifier,
	adoption_token: is_string( $ran_booster_token ) ? $ran_booster_token : ''
);
$ran_booster_result     = array(
	'label'          => $ran_booster_label,
	'status'         => 'loser',
	'attempt_id'     => null,
	'correlation_id' => null,
);
try {
	global $wpdb;
	$ran_booster_database = new class( $wpdb, $ran_booster_ready_marker, $ran_booster_release_marker, $ran_booster_identifier ) extends \wpdb {
		private bool $barrier_reached = false;

		/** @param \wpdb $database The actual WordPress connection wrapped by this installed proof. */
		public function __construct(
			private \wpdb $database,
			private string $ready_marker,
			private string $release_marker,
			private string $identifier
		) {
			$this->last_error  = '';
			$this->options     = $database->options;
			$this->prefix      = $database->prefix;
			$this->base_prefix = $database->base_prefix;
			$this->dbname      = $database->dbname;
			$this->dbh         = $database->dbh;
			$this->is_mysql    = $database->is_mysql;
			$this->ready       = $database->ready;
		}

		/**
		 * @param literal-string $query
		 * @param mixed          ...$args
		 */
		public function prepare( $query, ...$args ): string {
			$prepared = $this->database->prepare( $query, ...$args );
			if ( ! is_string( $prepared ) ) {
				throw new RuntimeException( 'The delivery-intake fixture query could not be prepared.' );
			}

			return $prepared;
		}

		public function db_server_info(): string {
			return (string) $this->database->db_server_info();
		}

		/** @param bool $suppress */
		public function suppress_errors( $suppress = true ): bool {
			return (bool) $this->database->suppress_errors( $suppress );
		}

		/**
		 * @param string $query
		 * @return int|bool
		 */
		public function query( $query ) {
			$result           = $this->database->query( $query );
			$this->last_error = (string) $this->database->last_error;

			return $result;
		}

		/**
		 * @param string               $table
		 * @param array<string, mixed> $data
		 * @param mixed                $format
		 * @return int|bool
		 */
		public function insert( $table, $data, $format = null ) {
			$result           = $this->database->insert( $table, $data, $format );
			$this->last_error = (string) $this->database->last_error;

			return $result;
		}

		/**
		 * @param string|null $query
		 * @param int         $x
		 * @param int         $y
		 */
		public function get_var( $query = null, $x = 0, $y = 0 ): ?string {
			$result           = $this->database->get_var( $query, $x, $y );
			$this->last_error = (string) $this->database->last_error;

			return $result;
		}

		/**
		 * @param string|null                  $query
		 * @param 'ARRAY_A'|'ARRAY_N'|'OBJECT' $output
		 * @param int<0, max>                  $y
		 * @return array<array-key, mixed>|object|null
		 */
		public function get_row( $query = null, $output = 'OBJECT', $y = 0 ) {
			$result           = $this->database->get_row( $query, $output, $y );
			$this->last_error = (string) $this->database->last_error;

			return $result;
		}

		/**
		 * @param string|null $query
		 * @param int         $x
		 * @return array<array-key, mixed>
		 */
		public function get_col( $query = null, $x = 0 ): array {
			$result           = $this->database->get_col( $query, $x );
			$this->last_error = (string) $this->database->last_error;

			return $result;
		}

		/**
		 * @param string               $table
		 * @param array<string, mixed> $data
		 * @param array<string, mixed> $where
		 * @param mixed                $format
		 * @param mixed                $where_format
		 * @return int|false
		 */
		public function update( $table, $data, $where, $format = null, $where_format = null ) {
			$result           = $this->database->update( $table, $data, $where, $format, $where_format );
			$this->last_error = (string) $this->database->last_error;

			return $result;
		}

		/**
		 * @param string               $table
		 * @param array<string, mixed> $where
		 * @param mixed                $where_format
		 * @return int|false
		 */
		public function delete( $table, $where, $where_format = null ) {
			$result           = $this->database->delete( $table, $where, $where_format );
			$this->last_error = (string) $this->database->last_error;

			return $result;
		}

		public function get_charset_collate(): string {
			return (string) $this->database->get_charset_collate();
		}

		/** @param string $text */
		public function esc_like( $text ): string {
			return (string) $this->database->esc_like( $text );
		}

		/**
		 * @param string|null $query
		 * @param string      $output
		 * @return array<array-key, mixed>|null
		 */
		public function get_results( $query = null, $output = 'OBJECT' ): ?array {
			unset( $output );
			// Both workers pause before acquiring the management-row lock, then genuinely contend on that lock.
			if ( ! $this->barrier_reached && $query === $this->prepare( 'SELECT * FROM %i WHERE package_type = %d AND package = %s AND CAST(package AS BINARY) = CAST(%s AS BINARY) LIMIT 2 FOR UPDATE', ran_booster_table_name(), 1, $this->identifier, $this->identifier ) ) {
				$this->barrier_reached = true;
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Disposable fixture owns exact native files, streams and cleanup paths; WordPress filesystem abstraction would change the proof.
				$ready = fopen( $this->ready_marker, 'x' );
				if ( false === $ready ) {
					throw new RuntimeException( 'The delivery-intake database barrier could not be created.' );
				}
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Disposable fixture owns exact native files, streams and cleanup paths; WordPress filesystem abstraction would change the proof.
				fwrite( $ready, "ready\n" );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Disposable fixture owns exact native files, streams and cleanup paths; WordPress filesystem abstraction would change the proof.
				fclose( $ready );
				$deadline = microtime( true ) + 15.0;
				while ( ! file_exists( $this->release_marker ) ) {
					if ( microtime( true ) >= $deadline ) {
						throw new RuntimeException( 'The delivery-intake database barrier timed out.' );
					}
					usleep( 50000 );
				}
			}
			$result           = $this->database->get_results( $query );
			$this->last_error = (string) $this->database->last_error;

			return is_array( $result ) ? $result : null;
		}
	};
	$ran_booster_attempts = ( new RAN\Deployment\DeploymentAttemptRepository( $ran_booster_database, database_lifecycle: new RAN\Storage\Database( $wpdb ) ) )->admit_webhook_batch(
		$ran_booster_provider,
		$ran_booster_delivery_id,
		$ran_booster_digest,
		array(
			array(
				'operation'               => 'update',
				'package_type'            => 'plugin',
				'provider_repository_id'  => 'fixture-repository-' . $ran_booster_run_id,
				'requested_ref'           => 'commit-' . $ran_booster_run_id,
				'package_source'          => 'branch',
				'package_source_revision' => 1,
				'request'                 => $ran_booster_request,
			),
		)
	);
	if ( ! is_file( $ran_booster_ready_marker ) ) {
		throw new RuntimeException( 'The delivery-intake admission completed without reaching the management-row lock barrier.' );
	}
	if ( 1 !== count( $ran_booster_attempts ) ) {
		throw new RuntimeException( 'The concurrent admission did not return one target.' );
	}
	$ran_booster_result = array(
		'label'          => $ran_booster_label,
		'status'         => 'winner',
		'attempt_id'     => $ran_booster_attempts[0]->get_id(),
		'correlation_id' => $ran_booster_attempts[0]->get_correlation_id(),
	);
} catch ( RAN\Deployment\DeploymentStorageFailure $failure ) {
	// A database-selected loser is safe; provider redelivery is the retry.
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Disposable fixture owns exact native files, streams and cleanup paths; WordPress filesystem abstraction would change the proof.
	fwrite( STDERR, 'Delivery-intake admission lost safely: ' . $failure->getMessage() . "\n" );
}
$ran_booster_json = wp_json_encode( $ran_booster_result );
// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Disposable fixture owns exact native files, streams and cleanup paths; WordPress filesystem abstraction would change the proof.
$ran_booster_file = fopen( $ran_booster_result_marker, 'x' );
if ( ! is_string( $ran_booster_json ) || false === $ran_booster_file ) {
	throw new RuntimeException( 'The delivery-intake result could not be written.' );
}
// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Disposable fixture owns exact native files, streams and cleanup paths; WordPress filesystem abstraction would change the proof.
fwrite( $ran_booster_file, $ran_booster_json . "\n" );
// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Disposable fixture owns exact native files, streams and cleanup paths; WordPress filesystem abstraction would change the proof.
fclose( $ran_booster_file );
