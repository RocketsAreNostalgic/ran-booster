<?php

use RAN\Activity\ActivityStore;
use RAN\Deployment\DeploymentAttemptRepository;
use RAN\Deployment\DeploymentOutcome;
use RAN\Deployment\DeploymentPolicy;
use RAN\Deployment\DeploymentRequest;
use RAN\Internal\CoreContainer;
use RAN\ManagedRepository;
use RAN\Storage\Database;
use RAN\Storage\DatabaseCompatibilityFailure;
use RAN\Storage\DatabaseLifecycleFailure;
use RAN\Storage\PackageMutationStatus;
use RAN\Storage\PackageStorageFailure;
use RAN\Storage\PluginRepository;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	throw new RuntimeException( 'This proof must run through WP-CLI.' );
}

$ran_booster_site = realpath( ABSPATH );
if ( ! is_string( $ran_booster_site ) || realpath( (string) getenv( 'RAN_BOOSTER_WORDPRESS_PATH' ) ) !== $ran_booster_site
	|| is_link( rtrim( ABSPATH, '/' ) ) || is_link( WP_CONTENT_DIR ) || is_link( WP_PLUGIN_DIR )
	|| realpath( WP_CONTENT_DIR ) !== $ran_booster_site . '/wp-content'
	|| realpath( WP_PLUGIN_DIR ) !== $ran_booster_site . '/wp-content/plugins'
	|| 'http://localhost' !== get_option( 'siteurl' )
	|| is_link( ABSPATH . '.ran-booster-disposable-test-site' )
	|| "RAN Booster disposable test site\n" !== file_get_contents( ABSPATH . '.ran-booster-disposable-test-site' ) ) {
	throw new RuntimeException( 'The database proof requires the exact marked disposable site.' );
}
require_once __DIR__ . '/../Storage/HistoricalIdentityMigration.php';

$ran_booster_container = require __DIR__ . '/core-container-fixture.php';
if ( ! $ran_booster_container instanceof CoreContainer ) {
	throw new RuntimeException( 'RAN Booster is not active.' );
}

$ran_booster_database = $ran_booster_container->make( Database::class );
$ran_booster_database->require_supported();
( new Database() )->install();

global $wpdb;
// Prove live MySQL/MariaDB drop-in capability checks and lower_case_table_names SQL predicates against the running server.
$ran_booster_drop_in        = rtrim( WP_CONTENT_DIR, '/\\' ) . '/db.php';
$ran_booster_marker_created = false;
if ( is_link( $ran_booster_drop_in ) ) {
	throw new RuntimeException( 'The disposable site already has a db.php link.' );
}
// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.PHP.NoSilencedErrors.Discouraged -- Exclusive creation protects existing drop-ins and fails through the smoke assertion.
$ran_booster_marker_handle = @fopen( $ran_booster_drop_in, 'xb' );
if ( false === $ran_booster_marker_handle ) {
	throw new RuntimeException( 'Could not exclusively create the disposable db.php smoke marker.' );
}
try {
	$ran_booster_marker = "<?php\n// Disposable smoke drop-in marker.\n";
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Write through the exclusively owned file handle.
	$ran_booster_marker_written = fwrite( $ran_booster_marker_handle, $ran_booster_marker );
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close the exclusively owned handle before using the marker.
	$ran_booster_marker_closed  = fclose( $ran_booster_marker_handle );
	$ran_booster_marker_created = true;
	if ( strlen( $ran_booster_marker ) !== $ran_booster_marker_written || ! $ran_booster_marker_closed ) {
		throw new RuntimeException( 'Could not write the disposable db.php smoke marker.' );
	}
	( new Database( $wpdb ) )->require_supported();

	$ran_booster_router_proof = static function ( wpdb $package_writer ): void {
		global $wpdb;
		$original_wpdb = $wpdb;
		if ( ! defined( 'DB_USER' ) || ! defined( 'DB_PASSWORD' ) || ! defined( 'DB_NAME' ) || ! defined( 'DB_HOST' ) ) {
			throw new RuntimeException( 'Drop-in proof requires installed WordPress database configuration.' );
		}
		$router                 = new class( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST ) extends wpdb {
			public wpdb $package_writer;

			/** @param string $query */
			public function query( $query ): int|bool {
				if ( str_starts_with( $query, 'DELETE FROM ' ) && str_contains( $query, 'ran_booster_packages' ) ) {
					return $this->package_writer->query( $query );
				}
				return parent::query( $query );
			}
		};
		$router->package_writer = $package_writer;
		try {
			$router->query( 'SET @ran_booster_router_test := CONNECTION_ID()' );
			$session = $router->get_var( 'SELECT @ran_booster_router_test' );
			if ( ! is_numeric( $session ) || $session !== $router->get_var( 'SELECT CONNECTION_ID()' )
				|| $session === $package_writer->get_var( 'SELECT CONNECTION_ID()' ) ) {
				throw new RuntimeException( 'Expected the router to keep its probe session separate from its package writer.' );
			}

			$router_queries = $router->num_queries;
			$writer_queries = $package_writer->num_queries;
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Exercise the replacement connection through WordPress's live database binding.
			$wpdb = $router;
			try {
				( new Database() )->require_recovery_ready();
				throw new RuntimeException( 'Expected the table-specific router to fail admission.' );
			} catch ( DatabaseCompatibilityFailure $failure ) {
				if ( 'database_drop_in' !== $failure->reason() ) {
					throw $failure;
				}
			}
			try {
				( new PluginRepository( new Database() ) )->recover_unlink(
					'fixture/fixture.php',
					'fixture-token',
					'fixture-digest',
					static function (): never {
						throw new RuntimeException( 'The routed drop-in entered guarded recovery.' );
					}
				);
				throw new RuntimeException( 'Expected guarded recovery to reject the routed drop-in.' );
			} catch ( PackageStorageFailure $failure ) {
				if ( ! $failure->is_database_unsupported() || $router_queries !== $router->num_queries || $writer_queries !== $package_writer->num_queries ) {
					throw $failure;
				}
			}
		} finally {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore the original WordPress connection after the router proof.
			$wpdb = $original_wpdb;
			$router->close();
		}
	};
	$ran_booster_router_proof( $wpdb );
} finally {
	clearstatcache( true, $ran_booster_drop_in );
	if ( $ran_booster_marker_created && ! is_link( $ran_booster_drop_in ) ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Removes only the disposable db.php smoke marker created above.
		unlink( $ran_booster_drop_in );
	}
}
$ran_booster_read_error = static fn (): string => (string) $wpdb->last_error;
$wpdb->last_error       = '';
$ran_booster_mode       = $wpdb->get_var( 'SELECT @@lower_case_table_names' );
$ran_booster_status     = $wpdb->get_row( $wpdb->prepare( 'SHOW TABLE STATUS WHERE LOWER(Name) = %s', strtolower( $wpdb->options ) ) );
// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Native MySQL SHOW TABLE STATUS Engine column.
if ( '' !== $ran_booster_read_error() || ! in_array( (string) $ran_booster_mode, array( '0', '1', '2' ), true ) || ! is_object( $ran_booster_status ) || ! isset( $ran_booster_status->Engine ) ) {
	throw new RuntimeException( 'Live lower_case_table_names or case-insensitive SHOW TABLE STATUS probe failed.' );
}

$ran_booster_package_table = ran_booster_table_name();
$ran_booster_attempt_table = Database::attempt_table_name();

if ( '16.0' !== Database::$booster_db_version ) {
	throw new RuntimeException( 'The database smoke requires the schema 16.0 lifecycle.' );
}

$ran_booster_schema_seven_package = array(
	'package'                => 'ran-booster-schema-seven-marker/ran-booster-schema-seven-marker.php',
	'repository'             => 'example/schema-seven-marker',
	'branch'                 => 'schema-seven',
	'package_type'           => 1,
	'deployment_policy'      => DeploymentPolicy::DISABLED->value,
	'provider'               => 'gh',
	'provider_repository_id' => 'schema-seven-marker',
	'private'                => 0,
	'credential_id'          => null,
	'subdirectory'           => 'preserved-subdirectory',
);
$ran_booster_schema_seven_attempt = array(
	'correlation_id'         => 'schema7preservation0000000000000',
	'source'                 => 'manual',
	'operation'              => 'update',
	'package_type'           => 'plugin',
	'package_slug'           => 'ran-booster-schema-seven-marker',
	'provider'               => 'gh',
	'provider_repository_id' => 'schema-seven-marker',
	'requested_ref'          => 'schema-seven',
	'resolved_ref'           => '0123456789abcdef0123456789abcdef01234567',
	'delivery_id'            => null,
	'delivery_digest'        => null,
	'state'                  => 'finished',
	'mutation_started_at'    => '2026-01-02 03:04:05',
	'outcome_code'           => DeploymentOutcome::CODE_NO_CHANGE,
	'request_json'           => '{"schema":7,"preserve":true}',
	'created_at'             => '2026-01-02 03:04:00',
	'finished_at'            => '2026-01-02 03:04:06',
);
$wpdb->delete( $ran_booster_package_table, array( 'package' => $ran_booster_schema_seven_package['package'] ) );
$wpdb->delete( $ran_booster_attempt_table, array( 'correlation_id' => $ran_booster_schema_seven_attempt['correlation_id'] ) );

$ran_booster_fetch_row               = static function ( string $ran_booster_table, string $column, int|string $value ) use ( $wpdb ): array {
	$query = is_int( $value )
		? $wpdb->prepare( 'SELECT * FROM %i WHERE %i = %d', $ran_booster_table, $column, $value )
		: $wpdb->prepare( 'SELECT * FROM %i WHERE %i = %s', $ran_booster_table, $column, $value );
	// The query is prepared immediately above with bound table, column and value placeholders.
	// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Both query branches above bind identifiers and the value through wpdb::prepare before this execution.
	$row = $wpdb->get_row( $query, ARRAY_A );
	if ( ! is_array( $row ) ) {
		throw new RuntimeException( 'The database smoke could not read a preservation marker.' );
	}

	return $row;
};
$ran_booster_show_create             = static function ( string $ran_booster_table ) use ( $wpdb ): string {
	$row = $wpdb->get_row( $wpdb->prepare( 'SHOW CREATE TABLE %i', $ran_booster_table ), ARRAY_N );
	if ( ! is_array( $row ) || ! isset( $row[1] ) || ! is_string( $row[1] ) ) {
		throw new RuntimeException( 'The database smoke could not inspect a fixture schema.' );
	}

	return $row[1];
};
$ran_booster_set_schema_version      = static function ( string $version ): void {
	if ( ! update_option( Database::VERSION_OPTION, $version, false )
		&& (string) get_option( Database::VERSION_OPTION, '' ) !== $version ) {
		throw new RuntimeException( 'The database smoke could not set its fixture schema version.' );
	}
};
$ran_booster_assert_rejected_version = static function (
	string $version,
	string $expected_reason
) use (
	$ran_booster_attempt_table,
	$ran_booster_fetch_row,
	$ran_booster_package_table,
	$ran_booster_schema_seven_attempt,
	$ran_booster_schema_seven_package,
	$ran_booster_set_schema_version,
	$ran_booster_show_create
): void {
	$package_before = $ran_booster_fetch_row( $ran_booster_package_table, 'package', $ran_booster_schema_seven_package['package'] );
	$attempt_before = $ran_booster_fetch_row( $ran_booster_attempt_table, 'correlation_id', $ran_booster_schema_seven_attempt['correlation_id'] );
	$schemas_before = array( $ran_booster_show_create( $ran_booster_package_table ), $ran_booster_show_create( $ran_booster_attempt_table ) );
	$ran_booster_set_schema_version( $version );
	$writes = array();
	$record = static function ( string $query ) use ( &$writes ): string {
		if ( preg_match( '/^\s*(INSERT|UPDATE|DELETE|REPLACE|ALTER|CREATE|DROP|TRUNCATE)\b/i', $query ) ) {
			$writes[] = $query;
		}
		return $query;
	};
	add_filter( 'query', $record );

	$rejected = false;
	try {
		try {
			( new Database() )->maybe_upgrade();
		} catch ( DatabaseLifecycleFailure $failure ) {
			if ( $expected_reason !== $failure->reason() ) {
				throw new RuntimeException( 'The database smoke received the wrong schema-version failure.' );
			}
			$rejected = true;
		}
		if ( ! $rejected || array() !== $writes ) {
			throw new RuntimeException( 'The database smoke accepted an unsupported stored schema version.' );
		}
		if ( (string) get_option( Database::VERSION_OPTION, '' ) !== $version ) {
			throw new RuntimeException( 'The database smoke changed a rejected schema version.' );
		}
		if ( $package_before !== $ran_booster_fetch_row( $ran_booster_package_table, 'package', $ran_booster_schema_seven_package['package'] )
			|| $attempt_before !== $ran_booster_fetch_row( $ran_booster_attempt_table, 'correlation_id', $ran_booster_schema_seven_attempt['correlation_id'] )
			|| array( $ran_booster_show_create( $ran_booster_package_table ), $ran_booster_show_create( $ran_booster_attempt_table ) ) !== $schemas_before ) {
			throw new RuntimeException( 'The database smoke found mutation after a rejected schema version.' );
		}
	} finally {
		remove_filter( 'query', $record );
		$ran_booster_set_schema_version( Database::$booster_db_version );
	}
};

try {
	if ( false === $wpdb->insert( $ran_booster_package_table, $ran_booster_schema_seven_package )
		|| false === $wpdb->insert( $ran_booster_attempt_table, $ran_booster_schema_seven_attempt ) ) {
		throw new RuntimeException( 'The database smoke could not seed hard-cut preservation rows.' );
	}
	// The disposable installation must have no unrelated management rows before changing its fixture schema.
	if ( 1 !== (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $ran_booster_package_table ) ) ) {
		throw new RuntimeException( 'The migration proof refuses unrelated management records.' );
	}
	$ran_booster_legacy_before  = $ran_booster_fetch_row( $ran_booster_package_table, 'package', $ran_booster_schema_seven_package['package'] );
	$ran_booster_history_before = $ran_booster_fetch_row( $ran_booster_attempt_table, 'correlation_id', $ran_booster_schema_seven_attempt['correlation_id'] );
	if ( false === $wpdb->query( $wpdb->prepare( 'ALTER TABLE %i CHANGE COLUMN package_type type tinyint(3) unsigned NOT NULL, DROP COLUMN adoption_token', $ran_booster_package_table ) ) ) {
		throw new RuntimeException( 'The exact predecessor schema could not be prepared.' );
	}
	$ran_booster_set_schema_version( '13.0' );
	// Historical algorithm is test-only; current production deliberately rejects schema13.
	( new \RAN\Tests\Storage\HistoricalIdentityMigration( new Database() ) )->migrate_adoption_identities( $ran_booster_package_table, $ran_booster_attempt_table );
	$ran_booster_set_schema_version( Database::$booster_db_version );
	$ran_booster_migrated = $ran_booster_fetch_row( $ran_booster_package_table, 'package', $ran_booster_schema_seven_package['package'] );
	$ran_booster_token    = $ran_booster_migrated['adoption_token'] ?? null;
	if ( ! is_string( $ran_booster_token ) || ! \RAN\AdoptionIdentity::matches( $ran_booster_token, 'gh', 'schema-seven-marker' ) ) {
		throw new RuntimeException( 'The predecessor record did not receive its first adoption identity.' );
	}
	unset( $ran_booster_legacy_before['adoption_token'], $ran_booster_migrated['adoption_token'] );
	if ( $ran_booster_legacy_before !== $ran_booster_migrated
		|| $ran_booster_history_before !== $ran_booster_fetch_row( $ran_booster_attempt_table, 'correlation_id', $ran_booster_schema_seven_attempt['correlation_id'] ) ) {
		throw new RuntimeException( 'Migration changed legacy package settings or invented history identity.' );
	}
	// Resume the earlier schema14 candidate shape (type plus token) without reminting identities.
	if ( false === $wpdb->query( $wpdb->prepare( 'ALTER TABLE %i CHANGE COLUMN package_type type tinyint(3) unsigned NOT NULL', $ran_booster_package_table ) ) ) {
		throw new RuntimeException( 'The prior candidate schema could not be prepared.' );
	}
	$ran_booster_set_schema_version( '13.0' );
	// Historical algorithm is test-only; current production deliberately rejects schema13.
	( new \RAN\Tests\Storage\HistoricalIdentityMigration( new Database() ) )->migrate_adoption_identities( $ran_booster_package_table, $ran_booster_attempt_table );
	$ran_booster_set_schema_version( Database::$booster_db_version );
	$ran_booster_prior_candidate = $ran_booster_fetch_row( $ran_booster_package_table, 'package', $ran_booster_schema_seven_package['package'] );
	if ( ( $ran_booster_prior_candidate['adoption_token'] ?? null ) !== $ran_booster_token ) {
		throw new RuntimeException( 'The prior candidate restart changed a stored adoption identity.' );
	}
	// Simulate a restart after DDL/backfill but before the version marker was committed.
	$ran_booster_set_schema_version( '13.0' );
	// Historical algorithm is test-only; current production deliberately rejects schema13.
	( new \RAN\Tests\Storage\HistoricalIdentityMigration( new Database() ) )->migrate_adoption_identities( $ran_booster_package_table, $ran_booster_attempt_table );
	$ran_booster_set_schema_version( Database::$booster_db_version );
	( new Database() )->install();
	$ran_booster_restarted = $ran_booster_fetch_row( $ran_booster_package_table, 'package', $ran_booster_schema_seven_package['package'] );
	if ( ( $ran_booster_restarted['adoption_token'] ?? null ) !== $ran_booster_token ) {
		throw new RuntimeException( 'Migration restart or repeated installation reminted adoption identity.' );
	}
	if ( 1 !== $wpdb->update( $ran_booster_package_table, array( 'adoption_token' => null ), array( 'package' => $ran_booster_schema_seven_package['package'] ) ) ) {
		throw new RuntimeException( 'The completed-migration corruption fixture could not be prepared.' );
	}
	( new Database() )->install();
	if ( null !== ( $ran_booster_fetch_row( $ran_booster_package_table, 'package', $ran_booster_schema_seven_package['package'] )['adoption_token'] ?? null ) ) {
		throw new RuntimeException( 'Completed migration silently regenerated corrupt identity.' );
	}
	// Exercise the live 15.0 -> 16.0 additive covering-index upgrade on the actual database server.
	$ran_booster_pre_upgrade_row = $ran_booster_fetch_row( $ran_booster_package_table, 'package', $ran_booster_schema_seven_package['package'] );
	if ( false === $wpdb->query( $wpdb->prepare( 'ALTER TABLE %i DROP INDEX provider_credential', $ran_booster_package_table ) ) ) {
		throw new RuntimeException( 'The schema-15.0 fixture could not drop the provider_credential index.' );
	}
	$ran_booster_set_schema_version( '15.0' );
	( new Database() )->maybe_upgrade();
	$ran_booster_upgraded_indexes = ( new Database() )->inspect_table_storage( $ran_booster_package_table )['indexes'];
	if ( '16.0' !== get_option( Database::VERSION_OPTION )
		|| array( false, array( 'provider', 'credential_id' ) ) !== ( $ran_booster_upgraded_indexes['provider_credential'] ?? null )
		|| $ran_booster_pre_upgrade_row !== $ran_booster_fetch_row( $ran_booster_package_table, 'package', $ran_booster_schema_seven_package['package'] ) ) {
		throw new RuntimeException( 'The live schema 15.0 to 16.0 upgrade did not restore provider_credential without altering rows.' );
	}
	$ran_booster_assert_rejected_version( '6.0', 'unsupported_old_schema' );
	$ran_booster_assert_rejected_version( '7.0', 'unsupported_old_schema' );
	$ran_booster_assert_rejected_version( '8.0', 'unsupported_old_schema' );
	$ran_booster_assert_rejected_version( '9.0', 'unsupported_old_schema' );
	$ran_booster_assert_rejected_version( '10.0', 'unsupported_old_schema' );
	$ran_booster_assert_rejected_version( '11.0', 'unsupported_old_schema' );
	$ran_booster_assert_rejected_version( '12.0', 'unsupported_old_schema' );
	$ran_booster_assert_rejected_version( '10.5', 'unknown_schema_version' );
	$ran_booster_assert_rejected_version( '13.0', 'unsupported_old_schema' );
	$ran_booster_assert_rejected_version( '14.0', 'unsupported_old_schema' );
	$ran_booster_assert_rejected_version( '17.0', 'newer_schema' );
	$ran_booster_assert_rejected_version( 'not-a-version', 'malformed_schema_version' );

	foreach ( array( $ran_booster_package_table, $ran_booster_attempt_table ) as $ran_booster_table ) {
		$ran_booster_table_status = $wpdb->get_row( $wpdb->prepare( 'SHOW TABLE STATUS WHERE Name = %s', $ran_booster_table ) );
		// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- MySQL SHOW TABLE STATUS returns the native Engine field.
		if ( ! is_object( $ran_booster_table_status ) || 0 !== strcasecmp( 'InnoDB', (string) ( $ran_booster_table_status->Engine ?? '' ) ) ) {
			throw new RuntimeException( 'The database smoke found a non-InnoDB Booster table.' );
		}
	}
} finally {
	$wpdb->delete( $ran_booster_package_table, array( 'package' => $ran_booster_schema_seven_package['package'] ) );
	$wpdb->delete( $ran_booster_attempt_table, array( 'correlation_id' => $ran_booster_schema_seven_attempt['correlation_id'] ) );
	$ran_booster_set_schema_version( Database::$booster_db_version );
}

$ran_booster_identifier   = 'ran-booster-database-smoke/ran-booster-database-smoke.php';
$ran_booster_directory    = WP_PLUGIN_DIR . '/ran-booster-database-smoke';
$ran_booster_fixture_path = WP_PLUGIN_DIR . '/' . $ran_booster_identifier;
if ( ! wp_mkdir_p( $ran_booster_directory ) ) {
	throw new RuntimeException( 'The database smoke could not create its disposable plugin directory.' );
}
$wpdb->delete(
	$ran_booster_attempt_table,
	array(
		'provider_repository_id' => 'database-smoke',
		'package_slug'           => 'ran-booster-database-smoke',
	)
);

$ran_booster_attempt = null;
try {
	$ran_booster_contents = "<?php\n/**\n * Plugin Name: RAN Booster Database Smoke\n * Version: 1.0.0\n */\n";
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Disposable CI fixture in the isolated WordPress checkout.
	if ( strlen( $ran_booster_contents ) !== file_put_contents( $ran_booster_fixture_path, $ran_booster_contents ) ) {
		throw new RuntimeException( 'The database smoke could not create its disposable plugin.' );
	}
	wp_clean_plugins_cache( false );

	$ran_booster_packages       = $ran_booster_container->make( PluginRepository::class );
	$ran_booster_fixture_plugin = $ran_booster_packages->installed_plugin_from_file( $ran_booster_identifier );
	$ran_booster_fixture_plugin->set_repository( new ManagedRepository( 'gh', 'example/database-smoke', 'database-smoke', 'main' ) );
	$ran_booster_fixture_plugin->set_deployment_policy( DeploymentPolicy::DISABLED );
	$ran_booster_packages->store( $ran_booster_fixture_plugin )->require_success();
	$ran_booster_stored = $ran_booster_packages->booster_plugin_from_file( $ran_booster_identifier );
	if ( DeploymentPolicy::DISABLED !== $ran_booster_stored->get_deployment_policy() ) {
		throw new RuntimeException( 'The database smoke could not verify its package record.' );
	}

	$ran_booster_attempts       = $ran_booster_container->make( DeploymentAttemptRepository::class );
	$ran_booster_request        = new DeploymentRequest(
		'example/database-smoke',
		null,
		false,
		'main',
		'ran-booster-database-smoke',
		null,
		DeploymentPolicy::DISABLED,
		1,
		adoption_token: $ran_booster_stored->get_adoption_token(),
		installed_identifier: $ran_booster_identifier
	);
	$ran_booster_attempt        = $ran_booster_attempts->admit_and_claim_manual(
		'update',
		'plugin',
		'gh',
		'database-smoke',
		$ran_booster_request,
		'main',
		'branch',
		1
	);
	$ran_booster_activity_store = $ran_booster_container->make( ActivityStore::class );
	$ran_booster_activity       = $ran_booster_activity_store->activity_history(
		array(
			'subject_type'     => 'plugin',
			'subject_identity' => $ran_booster_identifier,
		),
		null
	);
	$ran_booster_records        = array_values( array_filter( $ran_booster_activity['records'], static fn ( array $record ): bool => $record['correlation'] === $ran_booster_attempt->get_correlation_id() ) );
	$ran_booster_activity_facts = json_decode( (string) ( $ran_booster_records[0]['facts'] ?? '' ), true );
	$ran_booster_other_activity = $ran_booster_activity_store->activity_history( array( 'subject_identity' => 'ran-booster-database-smoke/another.php' ) );
	$ran_booster_case_activity  = $ran_booster_activity_store->activity_history( array( 'subject_identity' => strtoupper( $ran_booster_identifier ) ) );
	if ( ! $ran_booster_activity['available'] || 1 !== count( $ran_booster_records )
		|| $ran_booster_identifier !== $ran_booster_records[0]['subject_identity']
		|| ! is_array( $ran_booster_activity_facts ) || $ran_booster_attempt->get_id() !== ( $ran_booster_activity_facts['deployment_attempt_id'] ?? null )
		|| ! $ran_booster_other_activity['available'] || array() !== $ran_booster_other_activity['records']
		|| ! $ran_booster_case_activity['available'] || array() !== $ran_booster_case_activity['records'] ) {
		throw new RuntimeException( 'Activity package filtering must use the exact installed identifier rather than the directory slug.' );
	}
	$ran_booster_finished = $ran_booster_attempts->finish( $ran_booster_attempt->get_id(), DeploymentOutcome::from_code( DeploymentOutcome::CODE_NO_CHANGE ) );
	if ( $ran_booster_finished->get_id() !== $ran_booster_attempts->find_exact( $ran_booster_attempt->get_id() )?->get_id() ) {
		throw new RuntimeException( 'The database smoke could not verify its attempt record.' );
	}

	if ( ! defined( 'DB_USER' ) || ! defined( 'DB_PASSWORD' ) || ! defined( 'DB_NAME' ) || ! defined( 'DB_HOST' ) ) {
		throw new RuntimeException( 'Recovery proof requires installed WordPress database configuration.' );
	}
	$ran_booster_snapshot       = $ran_booster_packages->recovery_record( $ran_booster_identifier );
	$ran_booster_other_database = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
	$ran_booster_original_dbh   = $wpdb->__get( 'dbh' );
	$ran_booster_other_dbh      = $ran_booster_other_database->__get( 'dbh' );
	if ( ! $ran_booster_original_dbh instanceof mysqli || ! $ran_booster_other_dbh instanceof mysqli || $ran_booster_original_dbh === $ran_booster_other_dbh ) {
		throw new RuntimeException( 'Recovery proof requires two separate native database handles.' );
	}
	$ran_booster_second_schema = 'ran_booster_recovery_' . bin2hex( random_bytes( 6 ) );
	if ( false === $wpdb->query( $wpdb->prepare( 'CREATE DATABASE %i', $ran_booster_second_schema ) ) ) {
		throw new RuntimeException( 'Could not create the second disposable database.' );
	}
	$ran_booster_filtered = 0;
	$ran_booster_filter   = static function ( string $query ) use ( $ran_booster_package_table, &$ran_booster_filtered ): string {
		if ( in_array( $query, array( 'SELECT DATABASE() AS db_name', 'SET TRANSACTION ISOLATION LEVEL SERIALIZABLE', 'START TRANSACTION', 'COMMIT', 'ROLLBACK' ), true )
			|| str_starts_with( $query, 'SAVEPOINT ' ) || str_starts_with( $query, 'RELEASE SAVEPOINT ' )
			|| ( str_contains( $query, $ran_booster_package_table ) && ( str_starts_with( $query, 'SELECT ' ) || str_starts_with( $query, 'DELETE FROM ' ) ) ) ) {
			++$ran_booster_filtered;
		}
		return $query;
	};
	try {
		if ( false === $wpdb->query( $wpdb->prepare( 'CREATE TABLE %i.%i LIKE %i.%i', $ran_booster_second_schema, $ran_booster_package_table, DB_NAME, $ran_booster_package_table ) )
			|| 1 !== $wpdb->query( $wpdb->prepare( 'INSERT INTO %i.%i SELECT * FROM %i.%i WHERE id = %s', $ran_booster_second_schema, $ran_booster_package_table, DB_NAME, $ran_booster_package_table, $ran_booster_snapshot['id'] ) ) ) {
			throw new RuntimeException( 'Could not copy the management row into the second disposable database.' );
		}
		$ran_booster_probe_queries = array();
		$ran_booster_thread_id     = $ran_booster_original_dbh->thread_id;
		$ran_booster_switch_probe  = static function ( string $query ) use ( &$ran_booster_probe_queries, $ran_booster_original_dbh, $ran_booster_second_schema ): string {
			$ran_booster_probe_queries[] = $query;
			if ( 'SHOW ENGINES' === $query && ! $ran_booster_original_dbh->select_db( $ran_booster_second_schema ) ) {
				throw new RuntimeException( 'Could not select the second disposable database during the capability probe.' );
			}
			return $query;
		};
		add_filter( 'query', $ran_booster_switch_probe );
		try {
			( new Database() )->require_recovery_ready();
			throw new RuntimeException( 'First-call recovery readiness accepted a capability-probe database switch.' );
		} catch ( DatabaseLifecycleFailure $ran_booster_failure ) {
			if ( 'schema_read_failed' !== $ran_booster_failure->reason()
				|| array( 'SHOW ENGINES' ) !== $ran_booster_probe_queries
				|| $ran_booster_original_dbh !== $wpdb->__get( 'dbh' )
				|| $ran_booster_thread_id !== $ran_booster_original_dbh->thread_id ) {
				throw new RuntimeException( 'First-call recovery must reject a same-session database switch before schema verification.' );
			}
		} finally {
			remove_filter( 'query', $ran_booster_switch_probe );
			$wpdb->select( DB_NAME );
		}
		$ran_booster_guards = array(
			'handle replacement' => static function () use ( $wpdb, $ran_booster_other_dbh ): void {
				$wpdb->__set( 'dbh', $ran_booster_other_dbh );
			},
			'transaction loss'   => static function () use ( $ran_booster_original_dbh ): void {
				if ( ! $ran_booster_original_dbh->rollback() ) {
					throw new RuntimeException( 'Could not roll back the live InnoDB transaction from the guard.' );
				}
			},
			'database switch'    => static function () use ( $wpdb, $ran_booster_second_schema ): void {
				$wpdb->select( $ran_booster_second_schema );
				if ( $ran_booster_second_schema !== $wpdb->get_var( 'SELECT DATABASE()' ) ) {
					throw new RuntimeException( 'Could not select the second disposable database from the guard.' );
				}
			},
		);
		foreach ( $ran_booster_guards as $ran_booster_case => $ran_booster_guard ) {
			// Session status observes native DELETE statements as well as wpdb calls.
			$ran_booster_deletes = $wpdb->get_var( "SHOW SESSION STATUS LIKE 'Com_delete'", 1 );
			$ran_booster_ran     = false;
			add_filter( 'query', $ran_booster_filter );
			try {
				$ran_booster_conflict = $ran_booster_packages->recover_unlink(
					$ran_booster_identifier,
					$ran_booster_snapshot['adoption_token'],
					$ran_booster_snapshot['digest'],
					static function () use ( $ran_booster_guard, &$ran_booster_ran ): void {
						$ran_booster_guard();
						$ran_booster_ran = true;
					}
				);
			} finally {
				remove_filter( 'query', $ran_booster_filter );
				$wpdb->__set( 'dbh', $ran_booster_original_dbh );
				$wpdb->select( DB_NAME );
			}
			if ( ! $ran_booster_ran || PackageMutationStatus::CONFLICT !== $ran_booster_conflict->get_status()
				|| ! is_numeric( $ran_booster_deletes ) || $ran_booster_deletes !== $wpdb->get_var( "SHOW SESSION STATUS LIKE 'Com_delete'", 1 )
				|| $ran_booster_snapshot !== $ran_booster_packages->recovery_record( $ran_booster_identifier ) ) {
				throw new RuntimeException( 'Guarded recovery must preserve the original row without issuing DELETE after ' . $ran_booster_case . '.' );
			}
			// A separate transaction can acquire the row lock only after the original session released it.
			if ( false === $ran_booster_other_database->query( 'START TRANSACTION' ) ) {
				throw new RuntimeException( 'Could not start the row lock verification transaction.' );
			}
			try {
				$ran_booster_unlocked_id = $ran_booster_other_database->get_var( $ran_booster_other_database->prepare( 'SELECT id FROM %i WHERE id = %s FOR UPDATE NOWAIT', $ran_booster_package_table, $ran_booster_snapshot['id'] ) );
			} finally {
				$ran_booster_other_database->query( 'ROLLBACK' );
			}
			if ( $ran_booster_snapshot['id'] !== $ran_booster_unlocked_id ) {
				throw new RuntimeException( 'Guarded recovery did not release the original row lock after ' . $ran_booster_case . '.' );
			}
		}
		if ( $ran_booster_snapshot['adoption_token'] !== $wpdb->get_var( $wpdb->prepare( 'SELECT adoption_token FROM %i.%i WHERE id = %s', $ran_booster_second_schema, $ran_booster_package_table, $ran_booster_snapshot['id'] ) ) ) {
			throw new RuntimeException( 'Guarded recovery must preserve the matching row in the second database.' );
		}
		add_filter( 'query', $ran_booster_filter );
		$ran_booster_packages->recover_unlink(
			$ran_booster_identifier,
			$ran_booster_snapshot['adoption_token'],
			$ran_booster_snapshot['digest'],
			static function (): void {}
		)->require_success();
		if ( 0 !== $ran_booster_filtered ) {
			throw new RuntimeException( 'Guarded recovery SQL reached WordPress query filters.' );
		}
		remove_filter( 'query', $ran_booster_filter );
		if ( null !== $ran_booster_packages->native_recovery_record( $ran_booster_identifier ) ) {
			throw new RuntimeException( 'Guarded recovery did not remove the verified management row.' );
		}
	} finally {
		remove_filter( 'query', $ran_booster_filter );
		$wpdb->query( $wpdb->prepare( 'DROP DATABASE %i', $ran_booster_second_schema ) );
		$ran_booster_other_database->close();
	}
} finally {
	if ( null !== $ran_booster_attempt ) {
		$wpdb->delete( $wpdb->prefix . ActivityStore::TABLE_SUFFIX, array( 'correlation' => $ran_booster_attempt->get_correlation_id() ) );
	}
	$wpdb->delete( $ran_booster_package_table, array( 'package' => $ran_booster_identifier ) );
	$wpdb->delete(
		$ran_booster_attempt_table,
		array(
			'provider_repository_id' => 'database-smoke',
			'package_slug'           => 'ran-booster-database-smoke',
		)
	);
	// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Removes only the disposable CI fixture created above.
	is_file( $ran_booster_fixture_path ) && unlink( $ran_booster_fixture_path );
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Removes only the empty disposable CI fixture directory.
	is_dir( $ran_booster_directory ) && rmdir( $ran_booster_directory );
}

$ran_booster_activity_proof = require __DIR__ . '/activity-storage-smoke.php';
if ( ! is_callable( $ran_booster_activity_proof ) ) {
	throw new RuntimeException( 'The activity SQL proof is unavailable.' );
}
$ran_booster_activity_proof( $wpdb );

$ran_booster_option_proof = require __DIR__ . '/option-concurrency-smoke.php';
if ( ! is_callable( $ran_booster_option_proof ) ) {
	throw new RuntimeException( 'The option concurrency proof is unavailable.' );
}
$ran_booster_option_proof( $wpdb );

WP_CLI::success( 'RAN Booster database storage smoke passed on ' . $wpdb->db_server_info() . '.' ); // @phpstan-ignore class.notFound (External WP-CLI contract supplied by the installed eval-file process, outside the Composer-locked WordPress dependencies.)
