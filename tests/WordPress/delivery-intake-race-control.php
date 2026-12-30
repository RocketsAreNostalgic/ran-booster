<?php
/**
 * WP-CLI control fixture for concurrent webhook intake and HTTP + WP-Cron Push-to-Deploy proofs.
 *
 * Exercises Core's real database, encrypted webhook secret storage, REST webhook intake,
 * and normal WP-Cron deployment execution on a verified disposable WordPress installation.
 *
 * @package RAN\Booster\Tests
 */

use RAN\Activity\ActivityStore;
use RAN\Deployment\DeploymentCoordinator;
use RAN\Deployment\DeploymentOutcome;
use RAN\Deployment\DeploymentPolicy;
use RAN\Deployment\DeploymentRequest;
use RAN\Deployment\DeploymentStorageFailure;
use RAN\Deployment\WordPressWorkerWakeup;
use RAN\Internal\CoreContainer;
use RAN\Secrets\SecretsFile;
use RAN\Secrets\SiteKeyStore;
use RAN\Webhook\WebhookStateStore;

// Prevent WP-CLI control commands from spawning WP-Cron or poisoning doing_cron on shutdown.
remove_action( 'init', 'wp_cron' );
remove_action( 'shutdown', '_wp_cron' );

/**
 * Verify exact disposable WordPress boundaries before any filesystem or option mutation.
 *
 * @return array{plugin_root: string, siteurl: string, home: string}
 */
function ran_booster_delivery_assert_disposable_site(): array {
	if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
		throw new RuntimeException( 'The HTTP Push-to-Deploy proof requires WP-CLI.' );
	}
	require_once ABSPATH . 'wp-admin/includes/plugin.php';
	$expected_raw = getenv( 'RAN_BOOSTER_WORDPRESS_PATH' );
	$site_root    = realpath( ABSPATH );
	$plugin_root  = realpath( WP_PLUGIN_DIR );
	$siteurl      = (string) get_option( 'siteurl', '' );
	$home         = (string) get_option( 'home', '' );
	$loopback     = '/\Ahttp:\/\/(?:localhost|127\.0\.0\.1)(?::[0-9]{1,5})?\z/';

	if ( false === $site_root || ! is_string( $expected_raw ) || realpath( $expected_raw ) !== $site_root || rtrim( ABSPATH, '/' ) !== $site_root
		|| is_link( ABSPATH ) || is_link( WP_CONTENT_DIR ) || is_link( WP_PLUGIN_DIR )
		|| realpath( WP_CONTENT_DIR ) !== $site_root . '/wp-content' || $site_root . '/wp-content/plugins' !== $plugin_root
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Verify exact disposable-site marker before mutating files or options.
		|| is_link( ABSPATH . '.ran-booster-disposable-test-site' ) || ! is_file( ABSPATH . '.ran-booster-disposable-test-site' ) || "RAN Booster disposable test site\n" !== file_get_contents( ABSPATH . '.ran-booster-disposable-test-site' )
		|| is_link( $plugin_root . '/ran-booster' ) || ! is_plugin_active( 'ran-booster/ran-booster.php' )
		|| 1 !== preg_match( $loopback, $siteurl ) || 1 !== preg_match( $loopback, $home )
		|| ( defined( 'DISABLE_WP_CRON' ) && (bool) constant( 'DISABLE_WP_CRON' ) ) ) {
		throw new RuntimeException( 'The HTTP Push-to-Deploy proof requires an exact marked disposable WordPress site with WP-Cron enabled.' );
	}
	return array(
		'plugin_root' => $plugin_root,
		'siteurl'     => $siteurl,
		'home'        => $home,
	);
}

/** Resolve a validated, non-symlinked temporary directory inside the system temp root. */
function ran_booster_delivery_assert_temp_dir( mixed $raw_path ): string {
	$temp_root = realpath( sys_get_temp_dir() );
	$resolved  = is_string( $raw_path ) && '' !== $raw_path && ! is_link( $raw_path ) && is_dir( $raw_path ) ? realpath( $raw_path ) : false;
	if ( false === $temp_root || false === $resolved || ! str_starts_with( $resolved, $temp_root . DIRECTORY_SEPARATOR ) ) {
		throw new RuntimeException( 'The HTTP Push-to-Deploy temporary directory is invalid.' );
	}
	return $resolved;
}

/** @return array{slug: string, identifier: string, repo: string, repo_id: string, delivery_id: string, pushed_sha: string} */
function ran_booster_delivery_http_fixture( string $run_id ): array {
	$slug = 'ran-p2d-http-' . substr( $run_id, 0, 12 );
	return array(
		'slug'        => $slug,
		'identifier'  => $slug . '/' . $slug . '.php',
		'repo'        => 'fixture-owner/' . $slug,
		'repo_id'     => (string) ( 95000000 + ( (int) hexdec( substr( $run_id, 0, 6 ) ) % 4000000 ) ),
		'delivery_id' => 'p2d-http-push-' . $run_id,
		'pushed_sha'  => hash( 'sha1', 'p2d-http-commit-' . $run_id ),
	);
}

/** Build a minimal WordPress plugin header for the disposable Branch fixture. */
function ran_booster_delivery_plugin_php( string $repo, string $version ): string {
	return "<?php\n/*\nPlugin Name: RAN Push-to-Deploy HTTP Proof\nVersion: {$version}\nRequires at least: 7.0\nRequires PHP: 8.3\nUpdate URI: https://github.com/{$repo}\n*/\n";
}

/** @return array<string, mixed>|null */
function ran_booster_delivery_read_http_state( string $temp_dir ): ?array {
	$path = $temp_dir . '/http-state.json';
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read owned temporary proof state outside WordPress.
	$decoded = is_file( $path ) && ! is_link( $path ) ? json_decode( (string) file_get_contents( $path ), true ) : null;
	return is_array( $decoded ) ? $decoded : null;
}

/** @return list<array<string, mixed>> */
function ran_booster_delivery_read_jsonl( string $path ): array {
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read owned temporary proof log outside WordPress.
	$lines = is_file( $path ) && ! is_link( $path ) ? preg_split( '/\r?\n/', trim( (string) file_get_contents( $path ) ) ) : array();
	return array_values( array_filter( array_map( static fn ( string $line ): mixed => '' !== $line ? json_decode( $line, true ) : null, is_array( $lines ) ? $lines : array() ), 'is_array' ) );
}

/** Verify on-disk plugin header version, marker bytes, and inactive status. */
function ran_booster_delivery_assert_disk_state( string $plugin_root, string $slug, string $identifier, string $version, string $marker ): void {
	wp_clean_plugins_cache( false );
	$data = get_plugin_data( $plugin_root . '/' . $identifier, false, false );
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Verify exact fixture marker bytes on disk.
	if ( ( $data['Version'] ?? '' ) !== $version || file_get_contents( $plugin_root . '/' . $slug . '/proof-marker.txt' ) !== $marker || is_plugin_active( $identifier ) ) {
		throw new RuntimeException( 'The HTTP Push-to-Deploy plugin files on disk do not match expected version ' . $version . '.' );
	}
}

/** Verify passive inbound webhook verification evidence for the proof repository and signing secret. */
function ran_booster_delivery_assert_verified( CoreContainer $container, string $repo_id, string $secret_id ): void {
	$store  = $container->make( WebhookStateStore::class );
	$record = $store instanceof WebhookStateStore ? $store->find( 'gh', $repo_id ) : null;
	if ( ! is_array( $record ) || ! is_string( $record['last_verified_at'] ?? null ) || '' === $record['last_verified_at'] || ( $record['last_verified_secret_id'] ?? null ) !== $secret_id ) {
		throw new RuntimeException( 'Passive webhook delivery verification evidence was not recorded.' );
	}
}

/** Seed the disposable Branch plugin, signing secret, v2 archive, stub manifest, and signed push payload. */
function ran_booster_delivery_http_seed( CoreContainer $container, wpdb $wpdb, string $run_id, string $temp_dir ): void {
	$roots   = ran_booster_delivery_assert_disposable_site();
	$fixture = ran_booster_delivery_http_fixture( $run_id );
	$secrets = $container->make( SecretsFile::class );
	if ( ! $secrets instanceof SecretsFile ) {
		throw new RuntimeException( 'Core SecretsFile service is unavailable.' );
	}
	$secrets->assert_managed_storage_ready();
	$secrets_path = $secrets->path();
	$plugin_dir   = $roots['plugin_root'] . DIRECTORY_SEPARATOR . $fixture['slug'];
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir, WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Seed owned disposable v1 plugin fixture on disk.
	if ( ! is_string( $secrets_path ) || '' === $secrets_path || file_exists( $plugin_dir ) || is_link( $plugin_dir ) || ! mkdir( $plugin_dir, 0755 ) || false === file_put_contents( $plugin_dir . '/' . $fixture['slug'] . '.php', ran_booster_delivery_plugin_php( $fixture['repo'], '1.0.0' ) ) || false === file_put_contents( $plugin_dir . '/proof-marker.txt', 'v1-initial' ) ) {
		throw new RuntimeException( 'Could not seed the v1 HTTP Push-to-Deploy plugin fixture.' );
	}

	$v2_zip_path = $temp_dir . '/v2.zip';
	$zip         = new ZipArchive();
	if ( true !== $zip->open( $v2_zip_path, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
		throw new RuntimeException( 'Could not create the v2 HTTP Push-to-Deploy ZIP archive.' );
	}
	$zip_prefix = $fixture['slug'] . '-' . $fixture['pushed_sha'] . '/';
	$zip->addFromString( $zip_prefix . $fixture['slug'] . '.php', ran_booster_delivery_plugin_php( $fixture['repo'], '2.0.0' ) );
	$zip->addFromString( $zip_prefix . 'proof-marker.txt', 'v2-deployed-' . $fixture['pushed_sha'] );
	$zip->close();

	if ( 1 !== $wpdb->insert(
		ran_booster_table_name(),
		array(
			'package'                => $fixture['identifier'],
			'package_type'           => 1,
			'repository'             => $fixture['repo'],
			'branch'                 => 'main',
			'provider'               => 'gh',
			'provider_repository_id' => $fixture['repo_id'],
			'private'                => 0,
			'deployment_policy'      => 'automatic',
			'source'                 => 'branch',
			'source_revision'        => 1,
			'adoption_token'         => RAN\AdoptionIdentity::create( 'gh', $fixture['repo_id'] ),
		)
	) ) {
		throw new RuntimeException( 'Could not insert the managed Branch package row.' );
	}

	$activity_table  = $wpdb->prefix . ActivityStore::TABLE_SUFFIX;
	$min_activity_id = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $activity_table ) ) === $activity_table
		? (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COALESCE(MAX(id), 0) FROM %i', $activity_table ) )
		: 0;
	$missing_wakeup  = new stdClass();
	$orig_wakeup     = get_option( DeploymentCoordinator::LAST_WORKER_WAKEUP_OPTION, $missing_wakeup );
	// Snapshot uninitialized storage state and persist http-state.json before mutating SecretsFile.
	$state      = array(
		'secret_id'            => '',
		'storage_was_absent'   => SecretsFile::managed_files_are_absent( $secrets_path ) && null === ( new SiteKeyStore() )->load(),
		'min_activity_id'      => $min_activity_id,
		'had_last_wakeup'      => $missing_wakeup !== $orig_wakeup,
		'original_last_wakeup' => $missing_wakeup === $orig_wakeup ? null : $orig_wakeup,
		'seed_time'            => time(),
	);
	$state_json = wp_json_encode( $state );
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Persist pre-mutation proof state for cleanup before initializing encrypted storage.
	if ( ! is_string( $state_json ) || false === file_put_contents( $temp_dir . '/http-state.json', $state_json ) ) {
		throw new RuntimeException( 'Could not persist initial HTTP Push-to-Deploy proof state.' );
	}

	$secret             = 'ran_p2d_http_test_' . bin2hex( random_bytes( 24 ) );
	$state['secret_id'] = $secrets->save_webhook(
		'gh',
		null,
		array(
			'label'        => 'HTTP Push-to-Deploy proof ' . substr( $run_id, 0, 8 ),
			'scope'        => 'repository',
			'target'       => $fixture['repo'],
			'authority_id' => $fixture['repo_id'],
			'origin'       => 'manual',
		),
		$secret
	);

	$repo_id_int  = (int) $fixture['repo_id'];
	$payload_json = wp_json_encode(
		array(
			'ref'        => 'refs/heads/main',
			'after'      => $fixture['pushed_sha'],
			'deleted'    => false,
			'repository' => array(
				'id'        => $repo_id_int,
				'full_name' => $fixture['repo'],
			),
		)
	);
	$signature    = is_string( $payload_json ) ? 'sha256=' . hash_hmac( 'sha256', $payload_json, $secret ) : '';
	unset( $secret );
	$stub_repo     = array(
		'id'             => $repo_id_int,
		'name'           => $fixture['slug'],
		'full_name'      => $fixture['repo'],
		'private'        => false,
		'default_branch' => 'main',
		'owner'          => array( 'login' => 'fixture-owner' ),
		'branches'       => array(
			'main' => array(
				'sha'      => $fixture['pushed_sha'],
				'zip_path' => $v2_zip_path,
			),
		),
	);
	$manifest_json = wp_json_encode( array( 'repositories' => array( $fixture['repo'] => $stub_repo ) ) );
	$state_json    = wp_json_encode( $state );
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Write owned temporary proof artifacts and restrict signature permissions.
	if ( ! is_string( $payload_json ) || ! is_string( $manifest_json ) || ! is_string( $state_json ) || false === file_put_contents( $temp_dir . '/push-payload.json', $payload_json ) || false === file_put_contents( $temp_dir . '/push-signature', $signature ) || false === file_put_contents( $temp_dir . '/stub-manifest.json', $manifest_json ) || false === file_put_contents( $temp_dir . '/http-state.json', $state_json ) || ! chmod( $temp_dir . '/push-signature', 0600 ) ) {
		throw new RuntimeException( 'Could not write the HTTP Push-to-Deploy temporary fixtures.' );
	}
	delete_transient( 'doing_cron' );
	WP_CLI::line( $fixture['delivery_id'] . '|' . $roots['siteurl'] . '|' . $roots['home'] ); // @phpstan-ignore class.notFound (External WP-CLI contract supplied by the installed eval-file process, outside the Composer-locked WordPress dependencies.)
}

/** Assert that the signed HTTP POST queued the deployment without mutating plugin files synchronously. */
function ran_booster_delivery_http_assert_queued( CoreContainer $container, wpdb $wpdb, string $run_id, string $temp_dir ): void {
	$roots   = ran_booster_delivery_assert_disposable_site();
	$fixture = ran_booster_delivery_http_fixture( $run_id );
	$state   = ran_booster_delivery_read_http_state( $temp_dir );
	$rows    = $wpdb->get_results( $wpdb->prepare( 'SELECT state, requested_ref, package_slug FROM %i WHERE provider = %s AND delivery_id = %s', RAN\Storage\Database::attempt_table_name(), 'gh', $fixture['delivery_id'] ), ARRAY_A );
	if ( null === $state || ! is_string( $state['secret_id'] ?? null ) || '' === $state['secret_id'] || ! is_array( $rows ) || 1 !== count( $rows ) || 'queued' !== ( $rows[0]['state'] ?? null ) || ( $rows[0]['requested_ref'] ?? null ) !== $fixture['pushed_sha'] || ( $rows[0]['package_slug'] ?? null ) !== $fixture['slug'] || false === wp_get_scheduled_event( WordPressWorkerWakeup::HOOK, array() ) ) {
		throw new RuntimeException( 'The signed HTTP webhook POST did not queue one deployment attempt and schedule WP-Cron.' );
	}
	ran_booster_delivery_assert_verified( $container, $fixture['repo_id'], $state['secret_id'] );
	ran_booster_delivery_assert_disk_state( $roots['plugin_root'], $fixture['slug'], $fixture['identifier'], '1.0.0', 'v1-initial' );
	// Release the pre-POST doing_cron hold so the subsequent normal HTTP GET deterministically spawns wp-cron.php.
	delete_transient( 'doing_cron' );
}

/** Emit current attempt state, outcome code, and WP-Cron idleness for bounded polling. */
function ran_booster_delivery_http_poll( wpdb $wpdb, string $run_id ): void {
	$fixture = ran_booster_delivery_http_fixture( $run_id );
	$row     = $wpdb->get_row( $wpdb->prepare( 'SELECT state, outcome_code FROM %i WHERE provider = %s AND delivery_id = %s LIMIT 1', RAN\Storage\Database::attempt_table_name(), 'gh', $fixture['delivery_id'] ), ARRAY_A );
	$state   = is_array( $row ) && is_string( $row['state'] ?? null ) ? $row['state'] : 'missing';
	$outcome = is_array( $row ) && is_string( $row['outcome_code'] ?? null ) ? $row['outcome_code'] : '';
	$idle    = false === get_transient( 'doing_cron' ) && false === wp_get_scheduled_event( WordPressWorkerWakeup::HOOK, array() );
	WP_CLI::line( $state . '|' . $outcome . '|' . ( $idle ? 'idle' : 'busy' ) ); // @phpstan-ignore class.notFound (External WP-CLI contract supplied by the installed eval-file process, outside the Composer-locked WordPress dependencies.)
}

/**
 * Verify loopback HTTP interception and two-hop 302 zipball redirect evidence without credential leaks.
 *
 * @param list<array<string, mixed>> $intercepted  Sanitized intercept journal entries.
 * @param list<array<string, mixed>> $stub_entries Sanitized provider stub journal entries.
 */
function ran_booster_delivery_assert_http_evidence( int $heartbeat, array $intercepted, array $stub_entries, string $repo ): void {
	$blocked_outbound  = array_filter( $intercepted, static fn ( array $entry ): bool => 'blocked_outbound' === ( $entry['kind'] ?? null ) );
	$intercepted_api   = array_filter( $intercepted, static fn ( array $entry ): bool => 'intercepted' === ( $entry['kind'] ?? null ) && 'api.github.com' === ( $entry['host'] ?? null ) );
	$intercepted_dl    = array_filter( $intercepted, static fn ( array $entry ): bool => 'intercepted' === ( $entry['kind'] ?? null ) && 'codeload.github.com' === ( $entry['host'] ?? null ) );
	$intercepted_leaks = array_filter( $intercepted_dl, static fn ( array $entry ): bool => false !== ( $entry['has_auth_header'] ?? null ) );

	$zipball_hop1 = array_filter( $stub_entries, static fn ( array $entry ): bool => 'zipball' === ( $entry['endpoint'] ?? null ) && ( $entry['fixture'] ?? null ) === $repo );
	$zipball_hop2 = array_filter( $stub_entries, static fn ( array $entry ): bool => 'zipball_download' === ( $entry['endpoint'] ?? null ) && ( $entry['fixture'] ?? null ) === $repo );
	$stub_faults  = array_filter(
		$stub_entries,
		static fn ( array $entry ): bool => is_string( $entry['endpoint'] ?? null )
			&& ( str_ends_with( $entry['endpoint'], '_auth_leaked' ) || str_ends_with( $entry['endpoint'], '_wrong_host' ) )
	);

	$hop1_valid = array() !== $zipball_hop1 && array() === array_filter(
		$zipball_hop1,
		static fn ( array $entry ): bool => 302 !== ( $entry['status'] ?? null ) || 'api.github.com' !== ( $entry['host'] ?? null )
	);
	$hop2_valid = array() !== $zipball_hop2 && array() === array_filter(
		$zipball_hop2,
		static fn ( array $entry ): bool => 200 !== ( $entry['status'] ?? null ) || 'codeload.github.com' !== ( $entry['host'] ?? null ) || false !== ( $entry['has_auth_header'] ?? null )
	);

	if ( $heartbeat < 2
		|| array() !== $blocked_outbound
		|| array() === $intercepted_api
		|| array() === $intercepted_dl
		|| array() !== $intercepted_leaks
		|| array() !== $stub_faults
		|| ! $hop1_valid
		|| ! $hop2_valid ) {
		throw new RuntimeException( 'Loopback HTTP interception or local provider stub zipball redirect evidence failed.' );
	}
}

/** Assert that normal WP-Cron deployed v2.0.0 on disk, updated persisted Booster state, and used loopback HTTP. */
function ran_booster_delivery_http_assert_deployed( CoreContainer $container, wpdb $wpdb, string $run_id, string $temp_dir ): void {
	$roots   = ran_booster_delivery_assert_disposable_site();
	$fixture = ran_booster_delivery_http_fixture( $run_id );
	$state   = ran_booster_delivery_read_http_state( $temp_dir );
	if ( null === $state || ! is_string( $state['secret_id'] ?? null ) || ! is_int( $state['min_activity_id'] ?? null ) || ! is_int( $state['seed_time'] ?? null ) ) {
		throw new RuntimeException( 'The HTTP Push-to-Deploy proof state is incomplete.' );
	}

	ran_booster_delivery_assert_disk_state( $roots['plugin_root'], $fixture['slug'], $fixture['identifier'], '2.0.0', 'v2-deployed-' . $fixture['pushed_sha'] );

	$package_row = $wpdb->get_row( $wpdb->prepare( 'SELECT provider, provider_repository_id, deployment_policy, source FROM %i WHERE package_type = 1 AND package = %s AND CAST(package AS BINARY) = CAST(%s AS BINARY)', ran_booster_table_name(), $fixture['identifier'], $fixture['identifier'] ), ARRAY_A );
	$attempts    = $wpdb->get_results( $wpdb->prepare( 'SELECT state, requested_ref, resolved_ref, outcome_code, package_slug FROM %i WHERE provider = %s AND delivery_id = %s', RAN\Storage\Database::attempt_table_name(), 'gh', $fixture['delivery_id'] ), ARRAY_A );
	$activity    = $wpdb->get_results( $wpdb->prepare( 'SELECT status FROM %i WHERE id > %d AND subject_identity = %s AND operation = %s ORDER BY id DESC LIMIT 1', $wpdb->prefix . ActivityStore::TABLE_SUFFIX, $state['min_activity_id'], $fixture['identifier'], 'update' ), ARRAY_A );
	$last_wakeup = get_option( DeploymentCoordinator::LAST_WORKER_WAKEUP_OPTION, 0 );
	if ( ! is_array( $package_row ) || 'gh' !== ( $package_row['provider'] ?? null ) || ( $package_row['provider_repository_id'] ?? null ) !== $fixture['repo_id'] || 'automatic' !== ( $package_row['deployment_policy'] ?? null ) || 'branch' !== ( $package_row['source'] ?? null )
		|| ! is_array( $attempts ) || 1 !== count( $attempts ) || 'succeeded' !== ( $attempts[0]['state'] ?? null ) || ( $attempts[0]['requested_ref'] ?? null ) !== $fixture['pushed_sha'] || ( $attempts[0]['resolved_ref'] ?? null ) !== $fixture['pushed_sha'] || DeploymentOutcome::CODE_DEPLOYED !== ( $attempts[0]['outcome_code'] ?? null ) || ( $attempts[0]['package_slug'] ?? null ) !== $fixture['slug']
		|| ! is_array( $activity ) || 1 !== count( $activity ) || 'succeeded' !== ( $activity[0]['status'] ?? null )
		|| ! is_numeric( $last_wakeup ) || (int) $last_wakeup < $state['seed_time'] || false !== wp_get_scheduled_event( WordPressWorkerWakeup::HOOK, array() ) ) {
		throw new RuntimeException( 'Persisted Booster package, attempt, activity, or WP-Cron drain state did not match the deployed commit.' );
	}
	ran_booster_delivery_assert_verified( $container, $fixture['repo_id'], $state['secret_id'] );

	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read owned temporary heartbeat count outside WordPress.
	$heartbeat = is_file( $temp_dir . '/heartbeat' ) ? (int) trim( (string) file_get_contents( $temp_dir . '/heartbeat' ) ) : 0;
	ran_booster_delivery_assert_http_evidence(
		$heartbeat,
		ran_booster_delivery_read_jsonl( $temp_dir . '/intercept.jsonl' ),
		ran_booster_delivery_read_jsonl( $temp_dir . '/stub.jsonl' ),
		$fixture['repo']
	);
	WP_CLI::success( 'HTTP Push-to-Deploy proof passed: signed webhook POST queued deployment, normal WordPress HTTP triggered WP-Cron, and plugin files updated to 2.0.0 on disk.' ); // @phpstan-ignore class.notFound (External WP-CLI contract supplied by the installed eval-file process, outside the Composer-locked WordPress dependencies.)
}

/** Clean up every database row, secret, option, cron lock, and plugin file created by the HTTP proof. */
function ran_booster_delivery_http_cleanup( CoreContainer $container, wpdb $wpdb, string $run_id, string $temp_dir ): void {
	$roots   = ran_booster_delivery_assert_disposable_site();
	$fixture = ran_booster_delivery_http_fixture( $run_id );
	$state   = ran_booster_delivery_read_http_state( $temp_dir );

	if ( is_array( $state ) ) {
		! empty( $state['had_last_wakeup'] )
			? update_option( DeploymentCoordinator::LAST_WORKER_WAKEUP_OPTION, $state['original_last_wakeup'] ?? 0, false )
			: delete_option( DeploymentCoordinator::LAST_WORKER_WAKEUP_OPTION );
		$secrets = $container->make( SecretsFile::class );
		if ( $secrets instanceof SecretsFile && ! empty( $state['storage_was_absent'] ) ) {
			$secrets->delete_managed_storage( false );
		} elseif ( $secrets instanceof SecretsFile && is_string( $state['secret_id'] ?? null ) && '' !== $state['secret_id'] ) {
			$secrets->delete_webhook( 'gh', $state['secret_id'] );
		}
	}

	$webhook_state = $container->make( WebhookStateStore::class );
	if ( $webhook_state instanceof WebhookStateStore ) {
		$webhook_state->delete( 'gh', $fixture['repo_id'] );
	}
	$wpdb->query( (string) $wpdb->prepare( 'DELETE FROM %i WHERE provider = %s AND delivery_id = %s', RAN\Storage\Database::attempt_table_name(), 'gh', $fixture['delivery_id'] ) );
	$wpdb->query( (string) $wpdb->prepare( 'DELETE FROM %i WHERE package_type = 1 AND provider = %s AND package = %s', ran_booster_table_name(), 'gh', $fixture['identifier'] ) );
	$activity_table = $wpdb->prefix . ActivityStore::TABLE_SUFFIX;
	if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $activity_table ) ) === $activity_table ) {
		$wpdb->query( (string) $wpdb->prepare( 'DELETE FROM %i WHERE id > %d AND subject_identity IN (%s, %s, %s, %s)', $activity_table, is_array( $state ) && is_int( $state['min_activity_id'] ?? null ) ? $state['min_activity_id'] : 0, $fixture['identifier'], $fixture['repo'], 'gh:' . $fixture['repo_id'], $fixture['repo_id'] ) );
	}

	wp_clear_scheduled_hook( WordPressWorkerWakeup::HOOK, array() );
	delete_transient( 'doing_cron' );
	$target = $roots['plugin_root'] . DIRECTORY_SEPARATOR . $fixture['slug'];
	if ( 1 === preg_match( '/\Aran-p2d-http-[a-f0-9]{12}\z/', $fixture['slug'] ) && is_dir( $target ) && ! is_link( $target ) && realpath( $target ) === $target ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		WP_Filesystem();
		if ( true !== delete_plugins( array( $fixture['identifier'] ) ) || file_exists( $target ) || is_link( $target ) ) {
			throw new RuntimeException( 'WordPress could not delete the disposable HTTP Push-to-Deploy plugin fixture.' );
		}
	}
	wp_clean_plugins_cache( false );
}

// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolated fixture deliberately controls this WordPress global to exercise the real runtime boundary.
$mode               = $args[0] ?? '';
$ran_booster_run_id = $args[1] ?? '';
if ( ! is_string( $mode ) || ! is_string( $ran_booster_run_id ) || preg_match( '/^[a-f0-9]{24}$/D', $ran_booster_run_id ) !== 1 ) {
	throw new RuntimeException( 'The delivery-intake race control arguments are invalid.' );
}

global $wpdb;
$ran_booster_booster        = require __DIR__ . '/core-container-fixture.php';
$ran_booster_repository     = $ran_booster_booster->make( RAN\Deployment\DeploymentAttemptRepository::class );
$ran_booster_table          = RAN\Storage\Database::attempt_table_name();
$ran_booster_provider       = 'fixture-provider';
$ran_booster_delivery_id    = 'delivery-intake-race-' . $ran_booster_run_id;
$ran_booster_zero_id        = $ran_booster_delivery_id . '-zero';
$ran_booster_digest         = hash( 'sha256', 'authenticated-body-' . $ran_booster_run_id );
$ran_booster_identifier     = 'fixture-' . $ran_booster_run_id . '/fixture.php';
$ran_booster_new_identifier = 'new-' . $ran_booster_run_id . '/fixture.php';

if ( in_array( $mode, array( 'http-seed', 'http-assert-queued', 'http-assert-deployed', 'http-cleanup' ), true ) ) {
	$ran_booster_temp_dir = ran_booster_delivery_assert_temp_dir( $args[2] ?? '' );
	match ( $mode ) {
		'http-seed'            => ran_booster_delivery_http_seed( $ran_booster_booster, $wpdb, $ran_booster_run_id, $ran_booster_temp_dir ),
		'http-assert-queued'   => ran_booster_delivery_http_assert_queued( $ran_booster_booster, $wpdb, $ran_booster_run_id, $ran_booster_temp_dir ),
		'http-assert-deployed' => ran_booster_delivery_http_assert_deployed( $ran_booster_booster, $wpdb, $ran_booster_run_id, $ran_booster_temp_dir ),
		'http-cleanup'         => ran_booster_delivery_http_cleanup( $ran_booster_booster, $wpdb, $ran_booster_run_id, $ran_booster_temp_dir ),
	};
	return;
}
if ( in_array( $mode, array( 'http-poll', 'http-cron-hold', 'http-cron-clear' ), true ) ) {
	match ( $mode ) {
		'http-poll'       => ran_booster_delivery_http_poll( $wpdb, $ran_booster_run_id ),
		'http-cron-hold'  => set_transient( 'doing_cron', sprintf( '%.22F', microtime( true ) ), defined( 'WP_CRON_LOCK_TIMEOUT' ) ? (int) constant( 'WP_CRON_LOCK_TIMEOUT' ) : 60 ),
		'http-cron-clear' => delete_transient( 'doing_cron' ),
	};
	return;
}

if ( 'cleanup' === $mode ) {
	$ran_booster_result = $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE provider = %s AND delivery_id IN (%s, %s)', $ran_booster_table, $ran_booster_provider, $ran_booster_delivery_id, $ran_booster_zero_id ) );
	if ( false === $ran_booster_result ) {
		throw new RuntimeException( 'The delivery-intake race row could not be removed.' );
	}
	if ( false === $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE package_type = 1 AND provider = %s AND package IN (%s, %s)', ran_booster_table_name(), $ran_booster_provider, $ran_booster_identifier, $ran_booster_new_identifier ) ) ) {
		throw new RuntimeException( 'The delivery-intake management fixtures could not be removed.' );
	}
	return;
}

if ( 'seed' === $mode ) {
	// Synthetic installed identities exercise real management-row admission locks without filesystem mutation.
	foreach ( array(
		$ran_booster_identifier     => 'fixture-repository-',
		$ran_booster_new_identifier => 'new-repository-',
	) as $ran_booster_installed => $ran_booster_repository_prefix ) {
		$ran_booster_repository_id = $ran_booster_repository_prefix . $ran_booster_run_id;
		if ( 1 !== $wpdb->insert(
			ran_booster_table_name(),
			array(
				'package'                => $ran_booster_installed,
				'package_type'           => 1,
				'repository'             => 'group/subgroup/' . ( $ran_booster_identifier === $ran_booster_installed ? 'package-' : 'new-' ) . $ran_booster_run_id,
				'provider'               => $ran_booster_provider,
				'provider_repository_id' => $ran_booster_repository_id,
				'private'                => 1,
				'credential_id'          => 'race-credential',
				'deployment_policy'      => 'automatic',
				'adoption_token'         => RAN\AdoptionIdentity::create( $ran_booster_provider, $ran_booster_repository_id ),
			)
		) ) {
			throw new RuntimeException( 'The delivery-intake management fixture could not be seeded.' );
		}
	}
	return;
}

if ( 'cron-state' === $mode ) {
	$ran_booster_event = wp_get_scheduled_event( RAN\Deployment\WordPressWorkerWakeup::HOOK, array() );
	WP_CLI::line( // @phpstan-ignore class.notFound (External WP-CLI contract supplied by the installed eval-file process, outside the Composer-locked WordPress dependencies.)
		false === $ran_booster_event ? 'none' : wp_json_encode(
			array(
				'timestamp' => (int) $ran_booster_event->timestamp,
				'schedule'  => $ran_booster_event->schedule,
				'args'      => $ran_booster_event->args,
			)
		)
	);
	return;
}

if ( 'assert' === $mode ) {
	$ran_booster_results = array();
	// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolated fixture deliberately controls this WordPress global to exercise the real runtime boundary.
	foreach ( array( $args[2] ?? '', $args[3] ?? '' ) as $path ) {
		if ( ! is_string( $path ) || ! str_starts_with( $path, sys_get_temp_dir() . DIRECTORY_SEPARATOR ) ) {
			throw new RuntimeException( 'A delivery-intake result path is invalid.' );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Disposable fixture owns exact native files, streams and cleanup paths; WordPress filesystem abstraction would change the proof.
		$ran_booster_data = json_decode( (string) file_get_contents( $path ), true );
		if ( ! is_array( $ran_booster_data ) ) {
			throw new RuntimeException( 'A delivery-intake result is invalid.' );
		}
		$ran_booster_results[] = $ran_booster_data;
	}
	$ran_booster_statuses = array_column( $ran_booster_results, 'status' );
	sort( $ran_booster_statuses );
	if ( array( 'loser', 'winner' ) !== $ran_booster_statuses && array( 'winner', 'winner' ) !== $ran_booster_statuses ) {
		throw new RuntimeException( 'Concurrent delivery admission did not converge on a safe result.' );
	}
	$ran_booster_winners = array_values( array_filter( $ran_booster_results, static fn ( array $ran_booster_result ): bool => 'winner' === $ran_booster_result['status'] ) );
	if ( 1 !== count( $ran_booster_winners ) && 2 !== count( $ran_booster_winners ) ) {
		throw new RuntimeException( 'Concurrent delivery admission did not return a durable identity.' );
	}
	$ran_booster_winner = $ran_booster_winners[0];
	if (
		2 === count( $ran_booster_winners )
		&& (
			$ran_booster_winners[1]['attempt_id'] !== $ran_booster_winner['attempt_id']
			|| $ran_booster_winners[1]['correlation_id'] !== $ran_booster_winner['correlation_id']
		)
	) {
		throw new RuntimeException( 'Concurrent delivery admission returned conflicting identities.' );
	}
	$ran_booster_rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE provider = %s AND delivery_id = %s', $ran_booster_table, $ran_booster_provider, $ran_booster_delivery_id ), ARRAY_A );
	if ( ! is_array( $ran_booster_rows ) || 1 !== count( $ran_booster_rows ) || 'queued' !== $ran_booster_rows[0]['state'] || 'commit-' . $ran_booster_run_id !== $ran_booster_rows[0]['requested_ref'] ) {
		throw new RuntimeException( 'The race did not persist exactly one immutable queued target.' );
	}

	$ran_booster_request     = new DeploymentRequest( 'group/subgroup/package-' . $ran_booster_run_id, 'race-credential', true, 'main', 'fixture-' . $ran_booster_run_id, null, DeploymentPolicy::AUTOMATIC, null, installed_identifier: $ran_booster_identifier, adoption_token: (string) $wpdb->get_var( $wpdb->prepare( 'SELECT adoption_token FROM %i WHERE package_type = 1 AND package = %s AND CAST(package AS BINARY) = CAST(%s AS BINARY)', ran_booster_table_name(), $ran_booster_identifier, $ran_booster_identifier ) ) );
	$ran_booster_target      = array(
		'operation'               => 'update',
		'package_type'            => 'plugin',
		'provider_repository_id'  => 'fixture-repository-' . $ran_booster_run_id,
		'requested_ref'           => 'commit-' . $ran_booster_run_id,
		'package_source'          => 'branch',
		'package_source_revision' => 1,
		'request'                 => $ran_booster_request,
	);
	$ran_booster_new_request = new DeploymentRequest( 'group/subgroup/new-' . $ran_booster_run_id, 'race-credential', true, 'main', 'new-' . $ran_booster_run_id, null, DeploymentPolicy::AUTOMATIC, null, installed_identifier: $ran_booster_new_identifier, adoption_token: (string) $wpdb->get_var( $wpdb->prepare( 'SELECT adoption_token FROM %i WHERE package_type = 1 AND package = %s AND CAST(package AS BINARY) = CAST(%s AS BINARY)', ran_booster_table_name(), $ran_booster_new_identifier, $ran_booster_new_identifier ) ) );
	$ran_booster_new_target  = array(
		'operation'               => 'update',
		'package_type'            => 'plugin',
		'provider_repository_id'  => 'new-repository-' . $ran_booster_run_id,
		'requested_ref'           => 'new-commit-' . $ran_booster_run_id,
		'package_source'          => 'branch',
		'package_source_revision' => 1,
		'request'                 => $ran_booster_new_request,
	);
	$ran_booster_replay      = $ran_booster_repository->admit_webhook_batch( $ran_booster_provider, $ran_booster_delivery_id, $ran_booster_digest, array( $ran_booster_target, $ran_booster_new_target ) );
	if ( 1 !== count( $ran_booster_replay ) || $ran_booster_replay[0]->get_id() !== $ran_booster_winner['attempt_id'] || $ran_booster_replay[0]->get_correlation_id() !== $ran_booster_winner['correlation_id'] ) {
		throw new RuntimeException( 'A fresh provider replay did not preserve the winning target set.' );
	}
	$ran_booster_repository->admit_webhook_batch( $ran_booster_provider, $ran_booster_zero_id, $ran_booster_digest, array() );
	if ( array() !== $ran_booster_repository->admit_webhook_batch( $ran_booster_provider, $ran_booster_zero_id, $ran_booster_digest, array( $ran_booster_new_target ) ) ) {
		throw new RuntimeException( 'A zero-target delivery admitted a package added after acknowledgement.' );
	}
	$ran_booster_zero_rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE provider = %s AND delivery_id = %s', $ran_booster_table, $ran_booster_provider, $ran_booster_zero_id ), ARRAY_A );
	if ( ! is_array( $ran_booster_zero_rows ) || 1 !== count( $ran_booster_zero_rows ) || 'delivery' !== $ran_booster_zero_rows[0]['package_type'] || 'succeeded' !== $ran_booster_zero_rows[0]['state'] ) {
		throw new RuntimeException( 'The zero-target delivery acknowledgement is not durable and immutable.' );
	}
	try {
		$ran_booster_repository->admit_webhook_batch(
			$ran_booster_provider,
			$ran_booster_delivery_id,
			hash( 'sha256', 'different-body-' . $ran_booster_run_id ),
			array( $ran_booster_target )
		);
		throw new RuntimeException( 'Conflicting digest was accepted.' );
	} catch ( DeploymentStorageFailure $failure ) {
		if ( ! $failure->is_delivery_conflict() ) {
			throw $failure;
		}
	}
	WP_CLI::success( 'One immutable delivery identity, durable zero-target acknowledgement and conflict rejection were proven.' ); // @phpstan-ignore class.notFound (External WP-CLI contract supplied by the installed eval-file process, outside the Composer-locked WordPress dependencies.)
	return;
}

throw new RuntimeException( 'The delivery-intake race control mode is invalid.' );
