<?php
/**
 * In-memory wpdb connection double serving deployment attempts and activity rows for dashboard tests.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin\DashboardRouting;

use RAN\Deployment\DeploymentRequest;

final class DashboardActivityWpdb extends \wpdb {

	/** @var list<array<string, mixed>> */
	public array $rows = array();
	/** @var list<array<string, int|string|null>> */
	public array $activity_rows = array();
	/** @var list<string> */
	public array $reads       = array();
	public int $writes        = 0;
	public string $prefix     = 'wp_';
	public string $last_error = '';

	public function db_server_info(): string {
		return '8.4.6';
	}

	/**
	 * @param string $query
	 * @param mixed  ...$arguments
	 */
	public function prepare( $query, ...$arguments ): string {
		$query = (string) $query;
		foreach ( $arguments as $argument ) {
			$query = (string) preg_replace_callback(
				'/%[dis]/',
				static fn ( array $matches ): string => '%i' === $matches[0]
					? '`' . (string) $argument . '`'
					: ( '%d' === $matches[0] ? (string) (int) $argument : "'" . addslashes( (string) $argument ) . "'" ),
				$query,
				1
			);
		}

		return $query;
	}

	/**
	 * @param string $query
	 * @return int
	 */
	public function query( $query ) {
		unset( $query );
		++$this->writes;
		return 0;
	}

	/**
	 * @param string                    $table
	 * @param array<string, mixed>      $data
	 * @param array<string>|string|null $format
	 */
	public function insert( $table, $data, $format = null ): int|false {
		unset( $table, $data, $format );
		++$this->writes;
		return false;
	}

	/**
	 * @param string|null $query
	 * @param string      $output
	 * @return list<object>
	 */
	public function get_results( $query = null, $output = 'OBJECT' ): array {
		unset( $output );
		$query         = (string) $query;
		$this->reads[] = $query;
		if ( str_contains( $query, 'FROM wp_ran_booster_activity ' ) ) {
			$rows = $this->activity_rows;
			if ( str_contains( $query, "NOT (CAST(subject_type AS BINARY) IN (CAST('plugin' AS BINARY),CAST('theme' AS BINARY)) AND CAST(subject_identity AS BINARY) <> CAST('' AS BINARY))" ) ) {
				$rows = array_values( array_filter( $rows, static fn ( array $row ): bool => ! in_array( $row['subject_type'], array( 'plugin', 'theme' ), true ) || '' === $row['subject_identity'] ) );
			}
			if ( preg_match( "/CAST\\(provider AS BINARY\\) = CAST\\('([^']*)' AS BINARY\\)/", $query, $filter ) ) {
				$rows = array_values( array_filter( $rows, static fn ( array $row ): bool => ( $row['provider'] ?? null ) === $filter[1] ) );
			}
			if ( preg_match( "/CAST\\(subject_type AS BINARY\\) = CAST\\('([^']+)' AS BINARY\\)/", $query, $filter ) ) {
				$rows = array_values( array_filter( $rows, static fn ( array $row ): bool => $row['subject_type'] === $filter[1] ) );
			}
			if ( preg_match( "/CAST\\(subject_identity AS BINARY\\) = CAST\\('([^']+)' AS BINARY\\)/", $query, $filter ) ) {
				$rows = array_values( array_filter( $rows, static fn ( array $row ): bool => $row['subject_identity'] === $filter[1] ) );
			}
			if ( preg_match( "/CAST\\(correlation AS BINARY\\) = CAST\\('([^']+)' AS BINARY\\)/", $query, $filter ) ) {
				$rows = array_values( array_filter( $rows, static fn ( array $row ): bool => ( $row['correlation'] ?? null ) === $filter[1] ) );
			}
			if ( str_contains( $query, 'SELECT DISTINCT CAST(provider AS BINARY) AS provider, CAST(subject_type AS BINARY) AS subject_type, CAST(subject_identity AS BINARY) AS subject_identity' ) ) {
				$packages = array();
				foreach ( $rows as $row ) {
					if ( ! in_array( $row['subject_type'], array( 'plugin', 'theme' ), true ) || '' === $row['subject_identity'] ) {
						continue;
					}
					$packages[ $row['provider'] . "\0" . $row['subject_type'] . "\0" . $row['subject_identity'] ] = array_intersect_key( $row, array_flip( array( 'provider', 'subject_type', 'subject_identity' ) ) );
				}
				return array_map( static fn ( array $row ): object => (object) $row, array_values( $packages ) );
			}
			if ( str_contains( $query, 'SELECT CAST(provider AS BINARY) AS provider, MAX(CASE WHEN CAST(subject_type AS BINARY) IN' ) ) {
				$providers = array();
				foreach ( $rows as $row ) {
					$key                 = (string) ( $row['provider'] ?? '' );
					$providers[ $key ] ??= array(
						'provider'        => $key,
						'has_non_package' => '0',
					);
					if ( ! in_array( $row['subject_type'], array( 'plugin', 'theme' ), true ) || '' === $row['subject_identity'] ) {
						$providers[ $key ]['has_non_package'] = '1';
					}
				}
				return array_map( static fn ( array $row ): object => (object) $row, array_values( $providers ) );
			}
			if ( preg_match( '/sort_at = \'([^\']+)\' AND id < (\d+)/', $query, $boundary ) ) {
				$rows = array_values( array_filter( $rows, static fn ( array $row ): bool => $row['sort_at'] < $boundary[1] || ( $row['sort_at'] === $boundary[1] && $row['id'] < (int) $boundary[2] ) ) );
			}
			return array_map( static fn ( array $row ): object => (object) $row, $rows );
		}
		if ( 'SHOW ENGINES' === $query ) {
			return array(
				(object) array(
					'Engine'  => 'InnoDB',
					'Support' => 'DEFAULT',
				),
			);
		}
		if ( preg_match( '/WHERE id = (\\d+)/', $query, $matches ) === 1 ) {
			return array_values(
				array_map(
					static fn ( array $row ): object => (object) $row,
					array_filter( $this->rows, static fn ( array $row ): bool => (int) $row['id'] === (int) $matches[1] )
				)
			);
		}
		if ( str_contains( $query, 'package_type IN' ) ) {
			$rows = $this->rows;
			if ( preg_match( '/AND `package_slug` = \'([^\']+)\'/', $query, $filter ) ) {
				$rows = array_values( array_filter( $rows, static fn ( array $row ): bool => $row['package_slug'] === $filter[1] ) );
			}
			if ( preg_match( '/JSON_EXTRACT\(request_json, \'\$\.installed_identifier\'\)\) = \'([^\']+)\'/', $query, $filter ) ) {
				$rows = array_values( array_filter( $rows, static fn ( array $row ): bool => DeploymentRequest::from_json( (string) $row['request_json'] )->installed_identifier === $filter[1] ) );
			}
			if ( preg_match( '/created_at < \'([^\']+)\'.*\(\'deployment\' < \'activity\'/', $query, $boundary ) ) {
				$rows = array_values( array_filter( $rows, static fn ( array $row ): bool => $row['created_at'] < $boundary[1] ) );
			}
			if ( preg_match( '/AND id < (\\d+)/', $query, $matches ) === 1 ) {
				$rows = array_values( array_filter( $rows, static fn ( array $row ): bool => (int) $row['id'] < (int) $matches[1] ) );
			}
			usort( $rows, static fn ( array $left, array $right ): int => (int) $right['id'] <=> (int) $left['id'] );
			$limit = preg_match( '/LIMIT (\\d+)/', $query, $matches ) === 1 ? (int) $matches[1] : count( $rows );

			return array_map( static fn ( array $row ): object => (object) $row, array_slice( $rows, 0, $limit ) );
		}
		return array();
	}

	/** @return array<string, mixed> */
	public static function attempt( int $id, string $state ): array {
		$outcome_code = 'succeeded' === $state ? 'deployed' : 'preflight_failed';

		return array(
			'id'                      => $id,
			'correlation_id'          => str_pad( dechex( $id ), 32, '0', STR_PAD_LEFT ),
			'source'                  => 'manual',
			'operation'               => 'update',
			'package_type'            => 'plugin',
			'package_slug'            => 'example',
			'package_source'          => 'branch',
			'package_source_revision' => 1,
			'release_identity'        => null,
			'provider'                => 'gh',
			'provider_repository_id'  => 'repository-1',
			'requested_ref'           => 'main',
			'resolved_ref'            => str_repeat( 'f', 40 ),
			'delivery_id'             => null,
			'delivery_digest'         => null,
			'state'                   => $state,
			'mutation_started_at'     => null,
			'outcome_code'            => $outcome_code,
			'request_json'            => '{"repository":"org/example","credential_id":null,"private":false,"configured_branch":"main","package_slug":"example","subdirectory":null,"deployment_policy":"automatic","initiating_user_id":1,"maximum_artifact_bytes":52428800}',
			'created_at'              => '2026-07-19 00:00:00',
			'finished_at'             => '2026-07-19 00:00:00',
		);
	}
}
