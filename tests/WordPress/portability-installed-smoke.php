<?php
/**
 * Installed-WordPress consumer proofs for Portability API 6 (Core facade, dashboard HTTP, and WP Pusher Migrator).
 *
 * Every phase executes in a fresh WP-CLI request against the real installed plugins and a localhost HTTP
 * server with no production override or synthetic upload predicate.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

use RAN\AddOn\Portability\PortabilityCandidate;
use RAN\AddOn\Portability\PortabilityFacade;
use RAN\AddOn\Portability\PortabilityReviewResult;
use RAN\Admin\PortabilityController;
use RAN\Portability\BlueprintArchive;
use RAN\Portability\BlueprintCredential;
use RAN\Portability\BlueprintPackage;
use RAN\Portability\PackageBlueprint;
use RAN\Portability\PortabilityApplicationService;
use RAN\Deployment\DeploymentPolicy;
use RAN\Storage\Database;
use RAN\Secrets\SecretsFile;
use RAN\Storage\PluginNotFound;
use RAN\Storage\PluginRepository;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN_Booster_GitHubOfflineProviderFixture\Fixture;

if ( ! class_exists( Fixture::class, false ) ) {
	require_once dirname( __DIR__ ) . '/fixtures/ran-booster-github-offline-provider/src/Fixture.php';
}
Fixture::guard();
if ( ! defined( 'LOGGED_IN_COOKIE' ) || ! defined( 'AUTH_COOKIE' ) || ! defined( 'WP_CLI' ) || ! WP_CLI || ! current_user_can( 'manage_options' ) || ! current_user_can( 'install_plugins' ) ) {
	throw new RuntimeException( 'Consumer proof requires the disposable-site administrator.' );
}
$ran_booster_container         = require __DIR__ . '/core-container-fixture.php';
$ran_booster_facade            = $ran_booster_container->make( PortabilityFacade::class );
$ran_booster_secrets           = $ran_booster_container->make( SecretsFile::class );
$ran_booster_plugins           = $ran_booster_container->make( PluginRepository::class );
$ran_booster_phase             = $args[0] ?? '';
$ran_booster_migrator          = str_starts_with( $ran_booster_phase, 'migrator-' );
$ran_booster_dashboard_success = str_starts_with( $ran_booster_phase, 'dashboard-success-' );
$ran_booster_identity          = $ran_booster_migrator ? 'ran-migrator-fixture/plugin.php' : 'portability-consumer-proof/plugin.php';
if ( $ran_booster_dashboard_success ) {
	$ran_booster_identity = 'portability-dashboard-proof/plugin.php';
}
$ran_booster_repository = $ran_booster_dashboard_success ? 'fixtures/dashboard-consumer' : 'fixtures/consumer';
$ran_booster_path       = WP_PLUGIN_DIR . '/' . $ran_booster_identity;
$ran_booster_assert     = static function ( bool $condition, string $reason ): void {
	if ( ! $condition ) {
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed developer-authored CLI assertion, not HTML.
		throw new RuntimeException( 'Installed consumer proof: ' . $reason );
	}
};
$ran_booster_assert( defined( 'RAN_BOOSTER_PORTABILITY_API_VERSION' ) && 6 === RAN_BOOSTER_PORTABILITY_API_VERSION, 'expected public API 6' );
$ran_booster_assert( ! is_link( dirname( $ran_booster_path ) ) && ! is_link( $ran_booster_path ), 'non-symlinked target' );
$ran_booster_candidate = new PortabilityCandidate( 'plugin', $ran_booster_identity, 'Consumer proof', 'gh', 'fixtures/consumer', 'main', null, 'consumer-proof' );
$ran_booster_snapshot  = static function () use ( $ran_booster_secrets, $ran_booster_plugins, $ran_booster_identity, $ran_booster_path, $ran_booster_migrator ): array {
	global $wpdb;
	$tables = array();
	foreach ( array_merge( array( ran_booster_table_name(), Database::attempt_table_name() ), $ran_booster_migrator ? array( $wpdb->prefix . 'wppusher_packages' ) : array() ) as $table ) {
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY id', $table ), ARRAY_A );
		if ( ! is_array( $rows ) || '' !== $wpdb->last_error ) {
			throw new RuntimeException( 'Cannot snapshot installed package and attempt records.' );
		}
		$tables[] = hash( 'sha256', (string) wp_json_encode( $rows ) );
	}
	$path = $ran_booster_secrets->path();
	try {
		$ran_booster_plugins->booster_plugin_from_file( $ran_booster_identity );
		$managed = true;
	} catch ( PluginNotFound ) {
		$managed = false;
	}
	return array(
		'ciphertext' => null !== $path && is_file( $path ) ? hash_file( 'sha256', $path ) : null,
		'target'     => is_file( $ran_booster_path ) ? hash_file( 'sha256', $ran_booster_path ) : null,
		'managed'    => $managed,
		'tables'     => $tables,
	);
};
$ran_booster_no_calls  = static function () use ( $ran_booster_assert ): void {
	foreach ( Fixture::counters() as $key => $count ) {
		// Fresh bootstrap may construct the superseding provider, but must not call it.
		if ( 'factory_calls' !== $key ) {
			$ran_booster_assert( 0 === $count, 'unconsented consumer disclosed credentials or called provider' );
		}
	}
};

// Send a genuine authenticated multipart request through WordPress admin-ajax.
// When no shared session is passed, a new session is used only for this request and destroyed afterwards.
$ran_booster_dashboard = static function ( bool $apply, string $credential_action = 'import', bool $adopt = true, ?string $review_nonce = null, ?string $session_token = null, ?int $session_expiry = null ) use ( $ran_booster_identity, $ran_booster_repository, $ran_booster_assert ): array {
	$blueprint = new PackageBlueprint(
		array( new BlueprintPackage( 'plugin', $ran_booster_identity, 'Consumer proof', 'gh', 'offline-fixture:' . $ran_booster_repository, $ran_booster_repository, 'main', null ) ),
		array(
			new BlueprintCredential(
				'gh',
				'Consumer import proof',
				'classic',
				array( 'owner' => '' ),
				'ghp_' . str_repeat( 'c', 40 ),
				array(
					array(
						'type'       => 'plugin',
						'identifier' => $ran_booster_identity,
					),
				)
			),
		)
	);
	$archive   = getenv( 'RAN_BOOSTER_CONSUMER_ARCHIVE' );
	if ( ! is_string( $archive ) || ! is_file( $archive ) || is_link( $archive ) || realpath( $archive ) !== $archive ) {
		throw new RuntimeException( 'Private runner-owned archive required.' );
	}
	$sessions     = WP_Session_Tokens::get_instance( get_current_user_id() );
	$owns_session = false;
	if ( null === $session_token || null === $session_expiry ) {
		$owns_session   = true;
		$session_expiry = time() + 600;
		$session_token  = $sessions->create( $session_expiry );
	}
	$logged                      = wp_generate_auth_cookie( get_current_user_id(), $session_expiry, 'logged_in', $session_token );
	$_COOKIE[ LOGGED_IN_COOKIE ] = $logged;
	try {
		if ( 0 === filesize( $archive ) ) {
			( new BlueprintArchive() )->write_to( $archive, $blueprint, 'consumer-proof-password' );
		}
		$fields = array(
			'action'                          => $apply ? PortabilityController::APPLY_ACTION : PortabilityController::PREVIEW_ACTION,
			'nonce'                           => wp_create_nonce( $apply ? PortabilityController::APPLY_NONCE_ACTION : PortabilityController::PREVIEW_NONCE_ACTION ),
			'password'                        => 'consumer-proof-password',
			'credential_decisions[0][action]' => $credential_action,
			'row'                             => '0',
			'review_action'                   => 'adopt',
			'adopt'                           => $adopt ? '1' : '0',
			'selected_rows[]'                 => '0',
		);
		if ( null !== $review_nonce ) {
			$fields['review_nonce'] = $review_nonce;
		}
		$boundary = 'ran-consumer-' . bin2hex( random_bytes( 12 ) );
		$body     = '';
		foreach ( $fields as $name => $value ) {
			$body .= '--' . $boundary . "\r\nContent-Disposition: form-data; name=\"" . $name . "\"\r\n\r\n" . $value . "\r\n";
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads only this request's generated encrypted proof ZIP.
		$bytes = file_get_contents( $archive );
		$ran_booster_assert( is_string( $bytes ), 'read generated archive' );
		$body    .= '--' . $boundary . "\r\nContent-Disposition: form-data; name=\"blueprint\"; filename=\"blueprint.zip\"\r\nContent-Type: application/zip\r\n\r\n" . $bytes . "\r\n--" . $boundary . "--\r\n";
		$response = wp_remote_post(
			Fixture::expected_origin() . '/wp-admin/admin-ajax.php',
			array(
				'timeout'     => 30,
				'redirection' => 0,
				'headers'     => array(
					'Content-Type' => 'multipart/form-data; boundary=' . $boundary,
					'Cookie'       => LOGGED_IN_COOKIE . '=' . $logged . '; ' . AUTH_COOKIE . '=' . wp_generate_auth_cookie( get_current_user_id(), $session_expiry, 'auth', $session_token ),
				),
				'body'        => $body,
			)
		);
		$ran_booster_assert( ! is_wp_error( $response ) && 200 === wp_remote_retrieve_response_code( $response ), 'authenticated dashboard HTTP response' );
		$decoded = json_decode( wp_remote_retrieve_body( $response ), true );
		$ran_booster_assert( is_array( $decoded ) && true === ( $decoded['success'] ?? null ) && is_array( $decoded['data'] ?? null ), 'dashboard JSON success envelope' );
		if ( ! is_array( $decoded ) || ! is_array( $decoded['data'] ?? null ) ) {
			throw new RuntimeException( 'Dashboard response is invalid.' );
		}
		return $decoded['data'];
	} finally {
		if ( $owns_session ) {
			$sessions->destroy( $session_token );
		}
		unset( $_COOKIE[ LOGGED_IN_COOKIE ] );
	}
};


// Installed WP Pusher Migrator consumer (Portability API 6 read-only contract).
// Proves real HTTP review/apply adoption into Booster with deployments disabled while
// retained WP Pusher source rows remain completely untouched.
if ( $ran_booster_migrator ) {
	$ran_booster_assert( defined( 'WP_HTTP_BLOCK_EXTERNAL' ) && true === WP_HTTP_BLOCK_EXTERNAL && defined( 'WP_ACCESSIBLE_HOSTS' ) && 'localhost' === WP_ACCESSIBLE_HOSTS, 'site must block external HTTP and allow only localhost' );
	if ( 'migrator-preflight' === $ran_booster_phase ) {
		$ran_booster_assert(
			! file_exists( dirname( $ran_booster_path ) )
				&& ! file_exists( WP_PLUGIN_DIR . '/ran-booster-wp-pusher-migrator' )
				&& ! file_exists( WP_PLUGIN_DIR . '/wppusher' ),
			'fresh Migrator target and fixture plugins required'
		);
		return;
	}
	$ran_booster_state_path = getenv( 'RAN_BOOSTER_MIGRATOR_HTTP_STATE' );
	if ( ! is_string( $ran_booster_state_path ) || ! is_file( $ran_booster_state_path ) || is_link( $ran_booster_state_path ) || realpath( $ran_booster_state_path ) !== $ran_booster_state_path ) {
		throw new RuntimeException( 'Runner-owned private Migrator state file required.' );
	}
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Exact runner-owned private HTTP session state, never logged.
	$ran_booster_bytes = file_get_contents( $ran_booster_state_path );
	$ran_booster_state = is_string( $ran_booster_bytes ) && '' !== $ran_booster_bytes ? json_decode( $ran_booster_bytes, true ) : array();
	if ( ! is_array( $ran_booster_state ) ) {
		throw new RuntimeException( 'Invalid Migrator session state.' );
	}
	$ran_booster_migrator_source_id    = 734001;
	$ran_booster_migrator_ledger       = 'ran_booster_wp_pusher_migrator_smoke_owner';
	$ran_booster_migrator_expected_row = array(
		'id'           => $ran_booster_migrator_source_id,
		'package'      => $ran_booster_identity,
		'repository'   => 'fixtures/ran-migrator-fixture',
		'branch'       => 'main',
		'type'         => 1,
		'status'       => 1,
		'ptd'          => 0,
		'host'         => 'gh',
		'private'      => 0,
		'subdirectory' => null,
	);
	$ran_booster_migrator_read_source  = static function () use ( $ran_booster_assert, $ran_booster_migrator_source_id ): array {
		$ran_booster_assert(
			defined( 'RAN_BOOSTER_ADMIN_INTERACTION_API_VERSION' ) && 3 === constant( 'RAN_BOOSTER_ADMIN_INTERACTION_API_VERSION' ),
			'expected Admin Interaction API 3'
		);
		$ran_booster_assert(
			is_plugin_active( 'ran-booster-wp-pusher-migrator/ran-booster-wp-pusher-migrator.php' )
				&& ! is_plugin_active( 'wppusher/wppusher.php' ),
			'installed Migrator must be active and WP Pusher must remain inactive'
		);
		$controller_instance = null;
		$hook                = $GLOBALS['wp_filter']['admin_post_ran_booster_wp_pusher_migrator_package'] ?? null;
		if ( $hook instanceof WP_Hook ) {
			foreach ( $hook->callbacks as $callbacks ) {
				foreach ( $callbacks as $callback ) {
					$handler = $callback['function'] ?? null;
					if ( is_array( $handler )
						&& is_object( $handler[0] ?? null )
						&& 'handle_admin_post' === ( $handler[1] ?? null ) ) {
						$controller = new ReflectionObject( $handler[0] );
						if ( 'RAN\\BoosterWpPusherMigrator\\MigrationRequestController' === $controller->getName()
							&& WP_PLUGIN_DIR . '/ran-booster-wp-pusher-migrator/src/MigrationRequestController.php' === $controller->getFileName() ) {
							$controller_instance = $handler[0];
						}
					}
				}
			}
		}
		if ( ! is_object( $controller_instance ) ) {
			throw new RuntimeException( 'Installed consumer proof: actual API 6 Migrator admin-post route must be composed' );
		}
		$controller_reflection = new ReflectionObject( $controller_instance );
		$source                = $controller_reflection->getProperty( 'source' )->getValue( $controller_instance );
		if ( ! is_object( $source ) ) {
			throw new RuntimeException( 'Installed consumer proof: installed WpPusherSource instance required' );
		}
		$source_reflection = new ReflectionObject( $source );
		$ran_booster_assert(
			'RAN\\BoosterWpPusherMigrator\\WpPusherSource' === $source_reflection->getName()
				&& WP_PLUGIN_DIR . '/ran-booster-wp-pusher-migrator/src/WpPusherSource.php' === $source_reflection->getFileName(),
			'WpPusherSource must load from the installed Migrator plugin'
		);
		$table_present = (bool) $source_reflection->getMethod( 'supported_package_table_present' )->invoke( $source );
		$packages      = $source_reflection->getMethod( 'packages' )->invoke( $source );
		$ran_booster_assert( is_array( $packages ), 'installed WpPusherSource::packages() must return a list' );
		$found_fingerprint = null;
		$found_row         = null;
		foreach ( is_array( $packages ) ? $packages : array() as $package ) {
			if ( ! is_object( $package ) ) {
				continue;
			}
			$package_reflection = new ReflectionObject( $package );
			if ( $package_reflection->hasProperty( 'id' )
				&& $ran_booster_migrator_source_id === $package_reflection->getProperty( 'id' )->getValue( $package ) ) {
				$fingerprint       = $package_reflection->getMethod( 'fingerprint' )->invoke( $package );
				$row               = $package_reflection->getMethod( 'to_array' )->invoke( $package );
				$found_fingerprint = is_string( $fingerprint ) ? $fingerprint : null;
				$found_row         = is_array( $row ) ? $row : null;
			}
		}
		return array(
			'table_present'      => $table_present,
			'count'              => is_array( $packages ) ? count( $packages ) : 0,
			'present'            => null !== $found_row && null !== $found_fingerprint,
			'source_fingerprint' => $found_fingerprint,
			'row'                => $found_row,
		);
	};
	$ran_booster_migrator_table_hash   = static function ( array $snapshot ): string {
		$hash = is_array( $snapshot['tables'] ?? null ) ? ( $snapshot['tables'][2] ?? null ) : null;
		if ( ! is_string( $hash ) || '' === $hash ) {
			throw new RuntimeException( 'Installed consumer proof: WP Pusher package table snapshot is unavailable' );
		}
		return $hash;
	};
	$ran_booster_sessions              = WP_Session_Tokens::get_instance( get_current_user_id() );
	if ( 'migrator-cleanup' === $ran_booster_phase ) {
		global $wpdb;
		if ( is_string( $ran_booster_state['token'] ?? null ) && '' !== $ran_booster_state['token'] ) {
			$ran_booster_sessions->destroy( $ran_booster_state['token'] );
		}
		$ran_booster_owner = get_option( $ran_booster_migrator_ledger, null );
		if ( is_array( $ran_booster_owner ) ) {
			$ran_booster_readback = $ran_booster_migrator_read_source();
			$ran_booster_expected = is_string( $ran_booster_owner['fingerprint'] ?? null ) ? $ran_booster_owner['fingerprint'] : '';
			$ran_booster_assert( '' !== $ran_booster_expected && $ran_booster_readback['table_present'], 'cleanup requires owned source table and fingerprint' );
			$ran_booster_table = $wpdb->prefix . 'wppusher_packages';
			if ( $ran_booster_readback['present'] ) {
				$ran_booster_assert(
					is_string( $ran_booster_readback['source_fingerprint'] )
						&& hash_equals( $ran_booster_expected, $ran_booster_readback['source_fingerprint'] ),
					'cleanup refuses a modified WP Pusher source row'
				);
				$ran_booster_assert(
					1 === $wpdb->delete( $ran_booster_table, array( 'id' => $ran_booster_migrator_source_id ), array( '%d' ) ),
					'cleanup failed to delete owned fixture row'
				);
			}
			$ran_booster_after_cleanup = $ran_booster_migrator_read_source();
			$ran_booster_assert( 0 === $ran_booster_after_cleanup['count'], 'cleanup requires empty retained fixture inventory' );
			if ( true === ( $ran_booster_owner['table_created'] ?? false ) ) {
				$ran_booster_assert( 1 === preg_match( '/\A[A-Za-z0-9_]+\z/D', $wpdb->prefix ), 'valid database prefix required for fixture table cleanup' );
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Drops only the empty disposable smoke fixture table created by this run.
				$ran_booster_assert( false !== $wpdb->query( "DROP TABLE `{$ran_booster_table}`" ), 'cleanup failed to drop disposable fixture table' );
			}
			$ran_booster_assert( delete_option( $ran_booster_migrator_ledger ), 'cleanup failed to release fixture ownership' );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Clear this disposable proof's private HTTP state file on cleanup.
		if ( false === file_put_contents( $ran_booster_state_path, wp_json_encode( array(), JSON_THROW_ON_ERROR ), LOCK_EX ) ) {
			throw new RuntimeException( 'Cannot clear private Migrator HTTP state.' );
		}
		return;
	}
	if ( 'migrator-seed' === $ran_booster_phase ) {
		global $wpdb;
		$ran_booster_assert( array() === $ran_booster_state, 'fresh Migrator session state required' );
		$ran_booster_assert( Fixture::DIRECTORY === $ran_booster_container->make( ProviderRegistry::class )->github_supplier(), 'the offline provider fixture supplies gh' );
		$ran_booster_assert( null === get_option( $ran_booster_migrator_ledger, null ), 'no existing Migrator smoke ownership expected' );
		$ran_booster_initial = $ran_booster_migrator_read_source();
		$ran_booster_assert( 0 === $ran_booster_initial['count'], 'seeding requires empty WP Pusher source inventory' );
		$ran_booster_table_created = false;
		$ran_booster_table         = $wpdb->prefix . 'wppusher_packages';
		if ( ! $ran_booster_initial['table_present'] ) {
			$ran_booster_assert( 1 === preg_match( '/\A[A-Za-z0-9_]+\z/D', $wpdb->prefix ), 'valid database prefix required for fixture table' );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Exact validated prefix and constant WP Pusher 3.0.18 schema on a disposable site.
			$ran_booster_created = $wpdb->query( "CREATE TABLE `{$ran_booster_table}` (`id` mediumint NOT NULL,`package` varchar(255) NOT NULL,`repository` varchar(255) NOT NULL,`branch` varchar(255) NOT NULL,`type` int NOT NULL,`status` int NOT NULL,`ptd` int NOT NULL,`host` varchar(10) NOT NULL,`private` int NOT NULL,`subdirectory` varchar(255) NULL,PRIMARY KEY (`id`))" );
			$ran_booster_assert( false !== $ran_booster_created, 'could not create disposable WP Pusher source table' );
			$ran_booster_table_created = true;
		}
		// Omit format specifiers so WordPress preserves SQL NULL for subdirectory.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Seeds the single disposable smoke fixture row.
		$ran_booster_assert( 1 === $wpdb->insert( $ran_booster_table, $ran_booster_migrator_expected_row ), 'could not insert disposable WP Pusher source row' );
		$ran_booster_seeded = $ran_booster_migrator_read_source();
		$ran_booster_assert(
			$ran_booster_seeded['present']
				&& 1 === $ran_booster_seeded['count']
				&& is_string( $ran_booster_seeded['source_fingerprint'] )
				&& 1 === preg_match( '/\Av1:[a-f0-9]{64}\z/D', $ran_booster_seeded['source_fingerprint'] )
				&& $ran_booster_migrator_expected_row === $ran_booster_seeded['row'],
			'seeded WP Pusher source readback must match the exact installed WpPusherSource fingerprint'
		);
		$ran_booster_assert(
			add_option(
				$ran_booster_migrator_ledger,
				array(
					'fingerprint'   => $ran_booster_seeded['source_fingerprint'],
					'table_created' => $ran_booster_table_created,
				),
				'',
				false
			),
			'could not record disposable Migrator fixture ownership'
		);
		$ran_booster_assert( false === $ran_booster_facade->is_package_managed( 'plugin', $ran_booster_identity ), 'unmanaged Migrator fixture must report false before adoption' );
		$ran_booster_seed_snapshot = $ran_booster_snapshot();
		$ran_booster_state         = array(
			'token'              => $ran_booster_sessions->create( time() + 1800 ),
			'expiry'             => time() + 1800,
			'user'               => get_current_user_id(),
			'source_fingerprint' => $ran_booster_seeded['source_fingerprint'],
			'table_hash'         => $ran_booster_migrator_table_hash( $ran_booster_seed_snapshot ),
		);
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Persist only this disposable proof's private bounded HTTP session state; no production session store.
		if ( false === file_put_contents( $ran_booster_state_path, wp_json_encode( $ran_booster_state, JSON_THROW_ON_ERROR ), LOCK_EX ) ) {
			throw new RuntimeException( 'Cannot retain private Migrator HTTP state.' );
		}
		return;
	}
	if ( ! is_string( $ran_booster_state['token'] ?? null )
		|| ! is_int( $ran_booster_state['expiry'] ?? null )
		|| get_current_user_id() !== ( $ran_booster_state['user'] ?? null )
		|| ! is_string( $ran_booster_state['source_fingerprint'] ?? null )
		|| ! is_string( $ran_booster_state['table_hash'] ?? null ) ) {
		throw new RuntimeException( 'Migrator HTTP session prerequisite is missing.' );
	}
	$ran_booster_http = static function ( ?array $form = null ) use ( $ran_booster_state, $ran_booster_assert ): array {
		$headers = array( 'Cookie' => LOGGED_IN_COOKIE . '=' . wp_generate_auth_cookie( get_current_user_id(), $ran_booster_state['expiry'], 'logged_in', $ran_booster_state['token'] ) . '; ' . AUTH_COOKIE . '=' . wp_generate_auth_cookie( get_current_user_id(), $ran_booster_state['expiry'], 'auth', $ran_booster_state['token'] ) );
		$options = array(
			'timeout'     => 30,
			'redirection' => 0,
			'headers'     => $headers,
		);
		if ( null !== $form ) {
			$options['headers']['HX-Request'] = 'true';
			$options['headers']['HX-Target']  = $form['target'];
			$options['body']                  = $form['fields'];
			$response                         = wp_remote_post( Fixture::expected_origin() . '/wp-admin/admin-post.php', $options );
		} else {
			$response = wp_remote_get( Fixture::expected_origin() . '/wp-admin/admin.php?page=ran-booster-transporter', $options );
		}
		$ran_booster_assert( ! is_wp_error( $response ), 'Migrator authenticated HTTP transport' );
		return array(
			'status' => wp_remote_retrieve_response_code( $response ),
			'body'   => wp_remote_retrieve_body( $response ),
		);
	};
	$ran_booster_form = static function ( string $html, string $operation ) use ( $ran_booster_assert, $ran_booster_migrator_source_id ): array {
		$document = new DOMDocument();
		$document->loadHTML( '<?xml encoding="UTF-8"><table>' . $html . '</table>', LIBXML_NOERROR | LIBXML_NOWARNING );
		$xpath = new DOMXPath( $document );
		$forms = $xpath->query( '//form[input[@name="source_id" and @value="' . $ran_booster_migrator_source_id . '"] and input[@name="ran_booster_wp_pusher_migrator_action" and @value="' . $operation . '"]]' );
		$form  = false === $forms ? null : $forms->item( 0 );
		if ( ! $form instanceof DOMElement ) {
			throw new RuntimeException( 'Actual actionable Migrator form is missing.' );
		}
		$fields = json_decode( $form->getAttribute( 'hx-vals' ), true );
		if ( ! is_array( $fields ) ) {
			throw new RuntimeException( 'Actual enhanced Migrator transport fields are missing.' );
		}
		foreach ( $form->getElementsByTagName( 'input' ) as $input ) {
			if ( '' !== $input->getAttribute( 'name' ) ) {
				$fields[ $input->getAttribute( 'name' ) ] = $input->getAttribute( 'value' );
			}
		}
		$ran_booster_assert( 'ran_booster_wp_pusher_migrator_package' === ( $fields['action'] ?? null ) && is_string( $fields['_wpnonce'] ?? null ), 'actual authorized Migrator form' );
		$fields['credential_id'] = ''; // This fixture's retained source row is public.
		return array(
			'target' => ltrim( $form->getAttribute( 'hx-target' ), '#' ),
			'fields' => $fields,
		);
	};
	switch ( $ran_booster_phase ) {
		case 'migrator-review':
			$ran_booster_page = $ran_booster_http();
			$ran_booster_assert( 200 === $ran_booster_page['status'], 'real Transporter page' );
			$ran_booster_request = $ran_booster_form( $ran_booster_page['body'], 'review' );
			$ran_booster_assert( ( $ran_booster_request['fields']['source_fingerprint'] ?? null ) === $ran_booster_state['source_fingerprint'], 'form retains actual source fingerprint' );
			$ran_booster_review = $ran_booster_http( $ran_booster_request );
			$ran_booster_assert( 200 === $ran_booster_review['status'], 'actual Migrator review response' );
			$ran_booster_state['apply'] = $ran_booster_form( $ran_booster_review['body'], 'apply' );
			break;
		case 'migrator-apply':
			if ( ! is_array( $ran_booster_state['apply'] ?? null ) ) {
				throw new RuntimeException( 'Actual reviewed Migrator Apply form is required.' );
			}
			$ran_booster_before = $ran_booster_snapshot();
			$ran_booster_assert( ! $ran_booster_before['managed'], 'Migrator Apply requires an unmanaged target' );
			$ran_booster_response = $ran_booster_http( $ran_booster_state['apply'] );
			$ran_booster_assert(
				200 === $ran_booster_response['status']
					&& str_contains( $ran_booster_response['body'], 'data-ran-booster-wp-pusher-migration-complete="true"' )
					&& str_contains( $ran_booster_response['body'], 'WP Pusher record left untouched.' ),
				'fresh Migrator Apply completes read-only adoption'
			);
			wp_cache_delete( Fixture::COUNTERS, 'options' );
			$ran_booster_counts = Fixture::counters();
			$ran_booster_assert( $ran_booster_counts['provider_calls'] > 0, 'fresh Migrator Apply checks the superseding provider' );
			$ran_booster_after = $ran_booster_snapshot();
			$ran_booster_assert(
				$ran_booster_after['managed']
					&& $ran_booster_before['target'] === $ran_booster_after['target']
					&& $ran_booster_before['ciphertext'] === $ran_booster_after['ciphertext'],
				'Migrator adopts target without replacing package bytes or credentials'
			);
			$ran_booster_assert(
				$ran_booster_before['tables'][1] === $ran_booster_after['tables'][1]
					&& $ran_booster_migrator_table_hash( $ran_booster_before ) === $ran_booster_migrator_table_hash( $ran_booster_after ),
				'Migrator Apply must neither deploy nor mutate retained WP Pusher rows'
			);
			break;
		case 'migrator-complete':
			$ran_booster_readback = $ran_booster_migrator_read_source();
			$ran_booster_assert(
				$ran_booster_readback['present']
					&& 1 === $ran_booster_readback['count']
					&& is_string( $ran_booster_readback['source_fingerprint'] )
					&& hash_equals( $ran_booster_state['source_fingerprint'], $ran_booster_readback['source_fingerprint'] )
					&& $ran_booster_migrator_expected_row === $ran_booster_readback['row'],
				'API 6 read-only Apply must leave the retained WP Pusher source row completely untouched'
			);
			$ran_booster_after_readback = $ran_booster_snapshot();
			$ran_booster_assert( $ran_booster_state['table_hash'] === $ran_booster_migrator_table_hash( $ran_booster_after_readback ), 'retained WP Pusher table hash must remain identical after Apply' );
			$ran_booster_assert( true === $ran_booster_facade->is_package_managed( 'plugin', $ran_booster_identity ), 'fresh request must observe adopted Migrator package as managed' );
			$ran_booster_package = $ran_booster_plugins->booster_plugin_from_file( $ran_booster_identity );
			$ran_booster_assert( DeploymentPolicy::DISABLED === $ran_booster_package->get_deployment_policy(), 'Migrator adoption persists Disabled' );
			$ran_booster_assert( ! is_plugin_active( $ran_booster_identity ), 'Migrator adoption keeps the target plugin inactive' );
			$ran_booster_comparison = $ran_booster_container->make( PortabilityApplicationService::class )->compare_local( new BlueprintPackage( 'plugin', $ran_booster_identity, 'Migrator fixture', 'gh', 'offline-fixture:fixtures/ran-migrator-fixture', 'fixtures/ran-migrator-fixture', 'main', null ) );
			$ran_booster_assert( 'matching' === $ran_booster_comparison['state'] && 'unknown' === $ran_booster_comparison['installed_equality'], 'Migrator adoption is configuration equality only' );
			$ran_booster_reloaded = $ran_booster_http();
			$ran_booster_assert(
				200 === $ran_booster_reloaded['status']
					&& str_contains( $ran_booster_reloaded['body'], 'Already managed by Booster' )
					&& str_contains( $ran_booster_reloaded['body'], 'WP Pusher record left untouched.' )
					&& str_contains( $ran_booster_reloaded['body'], 'ran-booster-wp-pusher-migrator__completion-panel--visible' ),
				'reloaded Transporter page must show retained WP Pusher row as already managed with completion advisory'
			);
			$ran_booster_reload_dom = new DOMDocument();
			$ran_booster_reload_dom->loadHTML( '<?xml encoding="UTF-8">' . $ran_booster_reloaded['body'], LIBXML_NOERROR | LIBXML_NOWARNING );
			$ran_booster_remaining_forms = ( new DOMXPath( $ran_booster_reload_dom ) )->query( '//form[input[@name="source_id" and @value="' . $ran_booster_migrator_source_id . '"]]' );
			$ran_booster_assert( false !== $ran_booster_remaining_forms && 0 === $ran_booster_remaining_forms->length, 'already-managed WP Pusher row must not offer review or apply forms' );
			$ran_booster_sessions->destroy( $ran_booster_state['token'] );
			$ran_booster_state = array();
			break;
		default:
			throw new RuntimeException( 'Unknown Migrator consumer phase.' );
	}
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Persist only this disposable proof's private bounded HTTP session/form state; no production session store.
	if ( false === file_put_contents( $ran_booster_state_path, wp_json_encode( $ran_booster_state, JSON_THROW_ON_ERROR ), LOCK_EX ) ) {
		throw new RuntimeException( 'Cannot retain private Migrator HTTP state.' );
	}
	return;
}

switch ( $ran_booster_phase ) {
	case 'reset-counters':
		delete_option( Fixture::COUNTERS );
		break;
	case 'setup':
	case 'dashboard-success-setup':
		$ran_booster_assert( Fixture::DIRECTORY === $ran_booster_container->make( ProviderRegistry::class )->github_supplier(), 'the offline provider fixture supplies gh' );
		$ran_booster_assert( ! file_exists( dirname( $ran_booster_path ) ), 'fresh target required' );
		$ran_booster_assert( null !== $ran_booster_secrets->path(), 'configured encrypted credential storage required' );
		break;
	case 'seed-credential':
		$ran_booster_assert( ! isset( $ran_booster_secrets->credential_profiles( 'gh' )['consumer-proof'] ), 'fresh credential required' );
		$ran_booster_secrets->save_credential(
			'gh',
			'consumer-proof',
			array(
				'label'         => 'Consumer proof',
				'kind'          => 'classic',
				'configuration' => array( 'owner' => '' ),
			),
			'ghp_' . str_repeat( 'd', 40 )
		);
		break;
	case 'api-review':
		$ran_booster_choices = $ran_booster_facade->available_credentials( 'gh' );
		$ran_booster_assert(
			in_array(
				array(
					'id'    => 'consumer-proof',
					'label' => 'Consumer proof',
				),
				$ran_booster_choices,
				true
			) && ! str_contains( (string) wp_json_encode( $ran_booster_choices ), 'ghp_' ),
			'available_credentials() must expose only display-safe id and label for the seeded provider credential'
		);
		$ran_booster_review = $ran_booster_facade->review( $ran_booster_candidate, wp_create_nonce( $ran_booster_facade->nonce_action( 'review', $ran_booster_candidate, null ) ) );
		$ran_booster_assert( PortabilityReviewResult::ADOPT === $ran_booster_review->action, 'actionable public review required' );
		update_option( 'ran_booster_consumer_api_review', $ran_booster_review->fingerprint, false );
		break;
	case 'api-adopt':
		$ran_booster_saved = get_option( 'ran_booster_consumer_api_review' );
		if ( ! is_string( $ran_booster_saved ) ) {
			throw new RuntimeException( 'Fresh public review prerequisite is missing.' );
		}
		$ran_booster_assert( false === $ran_booster_facade->is_package_managed( 'plugin', $ran_booster_identity ), 'unmanaged plugin must report false before adoption' );
		$ran_booster_no_calls();
		$ran_booster_before = $ran_booster_snapshot();
		$ran_booster_result = $ran_booster_facade->apply( $ran_booster_candidate, $ran_booster_saved, wp_create_nonce( $ran_booster_facade->nonce_action( 'apply', $ran_booster_candidate, $ran_booster_saved ) ) );
		$ran_booster_assert( 'adopted' === $ran_booster_result->status && $ran_booster_result->target_verified, 'fresh public adoption must succeed' );
		$ran_booster_assert( true === $ran_booster_facade->is_package_managed( 'plugin', $ran_booster_identity ), 'adopted plugin must report true locally after adoption' );
		$ran_booster_counts = Fixture::counters();
		$ran_booster_assert( $ran_booster_counts['provider_calls'] > 0 && $ran_booster_counts['credential_material_returns'] > 0, 'fresh Apply must recheck current provider and credential' );
		$ran_booster_after = $ran_booster_snapshot();
		$ran_booster_assert( $ran_booster_before['target'] === $ran_booster_after['target'] && $ran_booster_before['ciphertext'] === $ran_booster_after['ciphertext'], 'adoption must not replace installed bytes or credential' );
		break;
	case 'adoption-readback':
	case 'dashboard-success-readback':
		$ran_booster_assert( true === $ran_booster_facade->is_package_managed( 'plugin', $ran_booster_identity ), 'fresh request must observe managed plugin via is_package_managed()' );
		$ran_booster_package = $ran_booster_plugins->booster_plugin_from_file( $ran_booster_identity );
		$ran_booster_assert( DeploymentPolicy::DISABLED === $ran_booster_package->get_deployment_policy(), 'fresh request must observe Disabled adoption' );
		$ran_booster_comparison = $ran_booster_container->make( PortabilityApplicationService::class )->compare_local( new BlueprintPackage( 'plugin', $ran_booster_identity, 'Consumer proof', 'gh', 'offline-fixture:' . $ran_booster_repository, $ran_booster_repository, 'main', null ) );
		$ran_booster_assert( 'matching' === $ran_booster_comparison['state'] && 'unknown' === $ran_booster_comparison['installed_equality'], 'matching configuration is not verified installed equality' );
		if ( $ran_booster_dashboard_success ) {
			$ran_booster_imported = get_option( 'ran_booster_consumer_dashboard_import' );
			$ran_booster_assert( is_string( $ran_booster_imported ) && $ran_booster_imported === $ran_booster_package->get_credential_id(), 'fresh request retains the explicitly imported credential binding' );
			$ran_booster_material = $ran_booster_secrets->credential_material( 'gh', $ran_booster_package->get_credential_id() );
			$ran_booster_assert( 'ghp_' . str_repeat( 'c', 40 ) === ( $ran_booster_material['secret'] ?? null ), 'fresh request reads the exact synthetic imported credential' );
			unset( $ran_booster_material );
		}
		break;
	case 'dashboard-review':
	case 'dashboard-success-review':
		$ran_booster_counts_before = Fixture::counters();
		$ran_booster_sessions      = WP_Session_Tokens::get_instance( get_current_user_id() );
		$ran_booster_session_token = null;
		$ran_booster_session_exp   = null;
		if ( $ran_booster_dashboard_success ) {
			$ran_booster_session_exp   = time() + 600;
			$ran_booster_session_token = $ran_booster_sessions->create( $ran_booster_session_exp );
		}
		try {
			$ran_booster_data = $ran_booster_dashboard( false, 'import', true, null, $ran_booster_session_token, $ran_booster_session_exp );
			$ran_booster_html = $ran_booster_data['html'] ?? null;
			$ran_booster_assert( is_string( $ran_booster_html ), 'dashboard HTML review required' );
			if ( ! is_string( $ran_booster_html ) ) {
				throw new RuntimeException( 'Missing dashboard review.' );
			}
			$ran_booster_document = new DOMDocument();
			$ran_booster_document->loadHTML( '<?xml encoding="UTF-8">' . $ran_booster_html, LIBXML_NOERROR | LIBXML_NOWARNING );
			$ran_booster_rows = ( new DOMXPath( $ran_booster_document ) )->query( '//tr[@data-portability-row="0"]' );
			$ran_booster_row  = false === $ran_booster_rows ? null : $ran_booster_rows->item( 0 );
			$ran_booster_assert( $ran_booster_row instanceof DOMElement && 'adopt' === $ran_booster_row->getAttribute( 'data-portability-action' ), 'actionable uploaded dashboard review required' );
			if ( ! $ran_booster_row instanceof DOMElement ) {
				throw new RuntimeException( 'Missing dashboard row.' );
			}
			$ran_booster_review_nonce = $ran_booster_row->getAttribute( 'data-portability-review-nonce' );
			$ran_booster_assert( '' !== $ran_booster_review_nonce, 'dashboard review must render row review nonce' );
			if ( $ran_booster_dashboard_success ) {
				// Keep this review's WordPress session alive across the separate no-consent and Apply phases so review_nonce verifies in the same session.
				update_option(
					'ran_booster_consumer_dashboard_review',
					array(
						'token'        => $ran_booster_session_token,
						'expiry'       => $ran_booster_session_exp,
						'user'         => get_current_user_id(),
						'review_nonce' => $ran_booster_review_nonce,
					),
					false
				);
			}
			wp_cache_delete( Fixture::COUNTERS, 'options' );
			$ran_booster_counts_after = Fixture::counters();
			$ran_booster_assert( $ran_booster_counts_after['credential_material_returns'] > $ran_booster_counts_before['credential_material_returns'], 'dashboard preview really used the temporary imported credential' );
		} catch ( Throwable $ran_booster_failure ) {
			if ( is_string( $ran_booster_session_token ) ) {
				$ran_booster_sessions->destroy( $ran_booster_session_token );
				delete_option( 'ran_booster_consumer_dashboard_review' );
			}
			throw $ran_booster_failure;
		}
		break;
	case 'dashboard-success-no-consent':
	case 'dashboard-success-apply':
		$ran_booster_review_state = get_option( 'ran_booster_consumer_dashboard_review' );
		if ( ! is_array( $ran_booster_review_state )
			|| ! is_string( $ran_booster_review_state['token'] ?? null ) || '' === $ran_booster_review_state['token']
			|| ! is_int( $ran_booster_review_state['expiry'] ?? null )
			|| get_current_user_id() !== ( $ran_booster_review_state['user'] ?? null )
			|| ! is_string( $ran_booster_review_state['review_nonce'] ?? null ) || '' === $ran_booster_review_state['review_nonce'] ) {
			throw new RuntimeException( 'Fresh dashboard review prerequisite is missing.' );
		}
		$ran_booster_session_token = $ran_booster_review_state['token'];
		$ran_booster_session_exp   = $ran_booster_review_state['expiry'];
		$ran_booster_review_nonce  = $ran_booster_review_state['review_nonce'];
		$ran_booster_before        = $ran_booster_snapshot();
		$ran_booster_assert( ! $ran_booster_before['managed'], 'dashboard success needs a distinct unmanaged target' );
		if ( 'dashboard-success-no-consent' === $ran_booster_phase ) {
			// Pass the real review_nonce rendered in the same session. Because review binds the credential
			// decision and adopt flag (and no real review can emit an adopt-row nonce for leave or adopt=0),
			// the controller's review_nonce check stops both unconsented variants first while the service's
			// credential-decision and adopt-consent guards remain defense in depth.
			foreach ( array( array( 'leave', true ), array( 'import', false ) ) as [ $ran_booster_decision, $ran_booster_adopt ] ) {
				$ran_booster_data = $ran_booster_dashboard( true, $ran_booster_decision, $ran_booster_adopt, $ran_booster_review_nonce, $ran_booster_session_token, $ran_booster_session_exp );
				$ran_booster_assert( 'skipped' === ( $ran_booster_data['status'] ?? null ) && 'none' === ( $ran_booster_data['credential_state'] ?? null ), 'missing import or adoption consent must skip' );
				$ran_booster_assert( $ran_booster_before === $ran_booster_snapshot(), 'unconsented dashboard action must preserve bytes, ciphertext and rows' );
			}
			// Verify missing and forged review_nonce values are refused on an otherwise valid Apply in the same session.
			foreach ( array( null, 'forged-review-nonce' ) as $ran_booster_invalid_nonce ) {
				$ran_booster_data = $ran_booster_dashboard( true, 'import', true, $ran_booster_invalid_nonce, $ran_booster_session_token, $ran_booster_session_exp );
				$ran_booster_assert(
					'skipped' === ( $ran_booster_data['status'] ?? null )
						&& 'none' === ( $ran_booster_data['credential_state'] ?? null )
						&& 'The reviewed selection changed or expired. Review the Blueprint again.' === ( $ran_booster_data['message'] ?? null ),
					'missing or forged review nonce must skip before verification or mutation'
				);
				$ran_booster_assert( $ran_booster_before === $ran_booster_snapshot(), 'missing or forged review nonce must preserve bytes, ciphertext and rows' );
			}
			wp_cache_delete( Fixture::COUNTERS, 'options' );
			$ran_booster_no_calls();
			break;
		}
		$ran_booster_sessions = WP_Session_Tokens::get_instance( get_current_user_id() );
		try {
			$ran_booster_profiles_before = array_keys( $ran_booster_secrets->credential_profiles( 'gh' ) );
			$ran_booster_data            = $ran_booster_dashboard( true, 'import', true, $ran_booster_review_nonce, $ran_booster_session_token, $ran_booster_session_exp );
			$ran_booster_assert( 'adopted' === ( $ran_booster_data['status'] ?? null ) && 'transferred_available' === ( $ran_booster_data['credential_state'] ?? null ), 'real dashboard Apply must adopt and import the selected credential' );
			$ran_booster_after = $ran_booster_snapshot();
			$ran_booster_assert( $ran_booster_after['managed'] && $ran_booster_before['target'] === $ran_booster_after['target'] && $ran_booster_before['ciphertext'] !== $ran_booster_after['ciphertext'], 'dashboard adoption preserves package bytes and persists credential import' );
			$ran_booster_assert( $ran_booster_before['tables'][1] === $ran_booster_after['tables'][1] && ! is_plugin_active( $ran_booster_identity ), 'dashboard adoption neither deploys nor activates the target' );
			$ran_booster_added = array_values( array_diff( array_keys( $ran_booster_secrets->credential_profiles( 'gh' ) ), $ran_booster_profiles_before ) );
			$ran_booster_assert( 1 === count( $ran_booster_added ), 'dashboard imports exactly one new credential profile' );
			$ran_booster_package = $ran_booster_plugins->booster_plugin_from_file( $ran_booster_identity );
			$ran_booster_assert( ( $ran_booster_added[0] ?? null ) === $ran_booster_package->get_credential_id(), 'dashboard binds the imported profile to its target' );
			update_option( 'ran_booster_consumer_dashboard_import', $ran_booster_package->get_credential_id(), false );
			wp_cache_delete( Fixture::COUNTERS, 'options' );
			$ran_booster_counts = Fixture::counters();
			$ran_booster_assert( $ran_booster_counts['provider_calls'] > 0 && $ran_booster_counts['credential_material_returns'] > 0, 'dashboard Apply freshly verifies through the superseding provider with the imported material' );
		} finally {
			$ran_booster_sessions->destroy( $ran_booster_session_token );
			delete_option( 'ran_booster_consumer_dashboard_review' );
		}
		break;
	default:
		throw new RuntimeException( 'Unknown consumer proof phase.' );
}
