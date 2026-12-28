<?php
/**
 * Installed-WordPress Booster Core self-update upgrade and survival proof (#2517).
 *
 * Executed across four separate WP-CLI processes by `release-capability-installed-smoke.sh`:
 * - `prepare`: snapshots the exact installed candidate Booster archive metadata/digests,
 *   seeds a managed release-asset plugin, distinctive general settings, and an encrypted
 *   GitHub credential, then rewrites the installed Booster version/release marker in place
 *   to a synthetic older release on the same channel so the next request boots an older
 *   verified Booster release.
 * - `upgrade`: boots the synthetic older Booster release, serves the exact candidate ZIP
 *   through a controlled GitHub cross-host `302` fixture, and upgrades Booster in place
 *   through WordPress's native `Plugin_Upgrader`, leaving it intact for shutdown settlement.
 * - `verify`: boots a fresh PHP process on the newly upgraded candidate Booster, verifies
 *   exact version/commit/file-digest integrity and survival of managed packages, settings,
 *   and decrypted credentials, then proves the upgraded Booster can discover, download across
 *   a cross-host `302` with Hop 1 auth and stripped Hop 2 auth, and natively install a
 *   follow-up plugin update.
 * - `cleanup`: idempotent teardown restoring pre-proof general settings, removing seeded
 *   package/credential storage and database key, and restoring the candidate ZIP if needed.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

use RAN\AdoptionIdentity;
use RAN\PackageSource;
use RAN\RepositoryProvider\RepositoryReleaseNativeTarget;
use RAN\Secrets\SecretsFile;
use RAN\Settings\GeneralPreferenceStore;
use RAN\Storage\PluginRepository;
use RAN\Troubleshooting\CoreSelfUpdateStatus;
use RAN\WordPress\CoreSelfUpdatePolicy;
use RAN\WordPress\ManagedReleaseTargetRegistrar;

( static function (): void {
	$assert = static function ( bool $condition, string $message ): void {
		if ( ! $condition ) {
			// Diagnostic exception is consumed by the disposable CLI proof, not rendered as HTML.
			throw new RuntimeException( $message );
		}
	};

	$site         = realpath( (string) getenv( 'RAN_BOOSTER_WORDPRESS_PATH' ) );
	$archive_root = realpath( (string) getenv( 'RAN_BOOSTER_RELEASE_CAPABILITY_ARCHIVE_ROOT' ) );
	$phase        = getenv( 'RAN_BOOSTER_SELF_UPDATE_PROOF_PHASE' );
	if ( ! ( defined( 'WP_CLI' ) && WP_CLI && current_user_can( 'manage_options' )
		&& '1' === getenv( 'RAN_BOOSTER_RELEASE_CAPABILITY_TEST_DISPOSABLE' )
		&& false !== $site && rtrim( ABSPATH, '/' ) === $site
		&& WP_CONTENT_DIR === $site . '/wp-content'
		&& WP_PLUGIN_DIR === $site . '/wp-content/plugins'
		&& get_theme_root() === $site . '/wp-content/themes'
		&& 'http://localhost' === get_option( 'siteurl' )
		&& is_file( $site . '/.ran-booster-disposable-test-site' )
		&& ! is_link( $site . '/.ran-booster-disposable-test-site' )
		&& false !== $archive_root
		&& is_string( $phase )
		&& in_array( $phase, array( 'prepare', 'upgrade', 'verify', 'cleanup' ), true ) ) ) {
		throw new RuntimeException( 'Core self-update proof requires the exact marked disposable CI site and valid phase.' );
	}
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Disposable fixture owns exact native files and marker checks.
	$marker = file_get_contents( $site . '/.ran-booster-disposable-test-site' );
	$assert( is_string( $marker ) && 'RAN Booster disposable test site' === trim( $marker ), 'Core self-update proof disposable marker mismatch.' );

	$booster_dir = WP_PLUGIN_DIR . '/ran-booster';
	foreach ( array( $site, WP_CONTENT_DIR, WP_PLUGIN_DIR, get_theme_root(), $booster_dir, $archive_root ) as $root ) {
		$assert( ! is_link( $root ) && realpath( $root ) === $root, 'Core self-update proof refuses symlinked or shared roots.' );
	}

	require_once ABSPATH . 'wp-admin/includes/file.php';
	require_once ABSPATH . 'wp-admin/includes/plugin.php';
	require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';

	$state_option          = 'ran_booster_self_update_proof_state';
	$settings_absent_token = '__ran_booster_self_update_option_absent__';
	$candidate_zip         = $archive_root . '/ran-booster-candidate.zip';
	$followup_slug         = 'ran-booster-self-update-pkg';
	$followup_file         = $followup_slug . '.php';
	$followup_identifier   = $followup_slug . '/' . $followup_file;
	$followup_directory    = WP_PLUGIN_DIR . '/' . $followup_slug;
	$followup_repository   = 'ran-booster-c4/' . $followup_slug;
	$followup_repo_id      = '959001';
	$followup_zip          = $archive_root . '/' . $followup_slug . '.zip';
	$fixture_token         = 'ghp_' . str_repeat( 'b', 36 );
	$manifest_files        = array( 'ran-booster.php', 'ran-booster-release.json', 'ran-booster-packages.json', 'autoload.php' );
	$seeded_history_rows   = 777;
	$seeded_history_days   = 45;
	$seeded_max_bytes      = 64 * 1024 * 1024;

	$read_marker = static function ( string $plugin_dir ) use ( $assert ): array {
		$marker_path = $plugin_dir . '/ran-booster-release.json';
		$assert( is_file( $marker_path ) && ! is_link( $marker_path ), 'Core release marker is missing.' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Disposable fixture reads plugin-owned release provenance directly.
		$raw     = file_get_contents( $marker_path );
		$decoded = is_string( $raw ) ? json_decode( $raw, true ) : null;
		$assert(
			is_array( $decoded )
			&& 'ran-booster-core-release' === ( $decoded['schema'] ?? null )
			&& 1 === ( $decoded['schema_version'] ?? null )
			&& is_string( $decoded['version'] ?? null )
			&& '' !== $decoded['version']
			&& is_string( $decoded['commit'] ?? null )
			&& 1 === preg_match( '/\A[0-9a-f]{40}\z/D', $decoded['commit'] ),
			'Core release marker is malformed.'
		);
		/** @var array{schema:string,schema_version:int,version:string,commit:string} $decoded */
		return $decoded;
	};

	$read_digests = static function ( string $plugin_dir, array $files ) use ( $assert ): array {
		$digests = array();
		foreach ( $files as $relative ) {
			$full = $plugin_dir . '/' . $relative;
			$assert( is_file( $full ) && ! is_link( $full ), 'Expected Core file missing: ' . $relative );
			$digest = hash_file( 'sha256', $full );
			$assert( is_string( $digest ), 'Unable to hash Core file: ' . $relative );
			$digests[ $relative ] = $digest;
		}
		return $digests;
	};

	$remove_followup_fixture = static function () use ( $followup_identifier, $followup_file, $followup_directory, $followup_repository, $followup_repo_id, $assert ): void {
		global $wpdb;
		if ( is_plugin_active( $followup_identifier ) ) {
			deactivate_plugins( $followup_identifier, true );
		}
		if ( is_dir( $followup_directory ) ) {
			$assert( ! is_link( $followup_directory ) && realpath( $followup_directory ) === $followup_directory, 'Refusing to clean unexpected follow-up fixture directory.' );
			$entries = scandir( $followup_directory );
			$assert( is_array( $entries ), 'Unable to inspect follow-up fixture directory.' );
			foreach ( $entries as $entry ) {
				if ( '.' === $entry || '..' === $entry ) {
					continue;
				}
				$assert( $followup_file === $entry && ! is_link( $followup_directory . '/' . $entry ) && is_file( $followup_directory . '/' . $entry ), 'Follow-up fixture directory contains unexpected file: ' . $entry );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Disposable fixture owns this exact temporary plugin file.
				$assert( unlink( $followup_directory . '/' . $entry ), 'Failed to remove follow-up fixture plugin file.' );
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Disposable fixture owns this exact temporary plugin directory.
			$assert( rmdir( $followup_directory ), 'Failed to remove follow-up fixture plugin directory.' );
		}
		$deleted = $wpdb->delete(
			ran_booster_table_name(),
			array(
				'package'                => $followup_identifier,
				'package_type'           => 1,
				'provider'               => 'gh',
				'provider_repository_id' => $followup_repo_id,
				'repository'             => $followup_repository,
			)
		);
		$assert( false !== $deleted && $deleted <= 1, 'Failed to remove follow-up fixture database row.' );
	};

	if ( 'cleanup' === $phase ) {
		$state = get_option( $state_option, null );
		$remove_followup_fixture();
		if ( is_file( $followup_zip ) && ! is_link( $followup_zip ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Disposable fixture owns this exact temporary archive.
			unlink( $followup_zip );
		}
		$container = require __DIR__ . '/core-container-fixture.php';
		$secrets   = $container->make( SecretsFile::class );
		if ( defined( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR' ) ) {
			$secrets->delete_managed_storage( false );
		}
		if ( is_array( $state ) && array_key_exists( 'previous_general_settings', $state ) ) {
			if ( $settings_absent_token === $state['previous_general_settings'] ) {
				delete_option( GeneralPreferenceStore::OPTION_NAME );
			} else {
				update_option( GeneralPreferenceStore::OPTION_NAME, $state['previous_general_settings'], false );
			}
		}
		if ( is_array( $state ) && is_string( $state['candidate_version'] ?? null ) && is_string( $state['candidate_commit'] ?? null ) ) {
			$current_marker = is_file( $booster_dir . '/ran-booster-release.json' ) ? $read_marker( $booster_dir ) : null;
			if ( null === $current_marker
				|| $current_marker['version'] !== $state['candidate_version']
				|| $current_marker['commit'] !== $state['candidate_commit'] ) {
				$assert( is_file( $candidate_zip ) && ! is_link( $candidate_zip ), 'Candidate backup ZIP missing during cleanup restore.' );
				$zip = new ZipArchive();
				$assert( true === $zip->open( $candidate_zip ), 'Unable to open candidate backup ZIP during cleanup restore.' );
				$assert( true === $zip->extractTo( WP_PLUGIN_DIR ), 'Unable to extract candidate backup ZIP during cleanup restore.' );
				$zip->close();
			}
		}
		wp_clean_plugins_cache( false );
		if ( ! is_plugin_active( 'ran-booster/ran-booster.php' ) ) {
			$assert( null === activate_plugin( 'ran-booster/ran-booster.php', '', false, true ), 'Unable to keep Booster active during cleanup.' );
		}
		delete_option( $state_option );
		delete_site_transient( 'update_plugins' );
		WP_CLI::success( // @phpstan-ignore class.notFound (External WP-CLI contract supplied by the installed eval-file process.)
			wp_json_encode(
				array(
					'phase'  => 'cleanup',
					'status' => 'complete',
				)
			)
		);
		return;
	}

	if ( 'prepare' === $phase ) {
		$assert( ! file_exists( $followup_directory ) && ! is_link( $followup_directory ), 'Follow-up fixture directory already exists.' );
		$assert( is_file( $candidate_zip ) && ! is_link( $candidate_zip ), 'Candidate Booster ZIP snapshot is missing.' );
		$assert( is_plugin_active( 'ran-booster/ran-booster.php' ), 'Booster must be active before self-update prepare.' );

		$candidate_plugin_data = get_plugin_data( $booster_dir . '/ran-booster.php', false, false );
		$candidate_version     = is_string( $candidate_plugin_data['Version'] ?? null ) ? $candidate_plugin_data['Version'] : '';
		$assert( '' !== $candidate_version && defined( 'RAN_BOOSTER_VERSION' ) && RAN_BOOSTER_VERSION === $candidate_version, 'Installed candidate Booster version mismatch.' );

		$candidate_marker = $read_marker( $booster_dir );
		$assert( $candidate_marker['version'] === $candidate_version, 'Candidate release marker version does not match plugin header.' );
		$candidate_commit = $candidate_marker['commit'];

		$candidate_policy = CoreSelfUpdatePolicy::detect( $booster_dir . '/ran-booster.php', $candidate_version, true );
		$assert( $candidate_policy->allows_native_discovery() && 'verified_release' === $candidate_policy->diagnostics()['reason'], 'Candidate Booster does not qualify as a verified release.' );

		$candidate_digests    = $read_digests( $booster_dir, $manifest_files );
		$candidate_zip_sha256 = hash_file( 'sha256', $candidate_zip );
		$assert( is_string( $candidate_zip_sha256 ) && 1 === preg_match( '/\A[0-9a-f]{64}\z/D', $candidate_zip_sha256 ), 'Unable to hash candidate Booster ZIP.' );

		// Seed distinctive non-default general settings through Booster's real store.
		$previous_general_settings = get_option( GeneralPreferenceStore::OPTION_NAME, $settings_absent_token );
		$container                 = require __DIR__ . '/core-container-fixture.php';
		$preferences               = new GeneralPreferenceStore();
		$lock_passthrough          = static fn ( callable $callback ): string => (string) $callback();
		$hide_ineligible           = static fn (): bool => false;

		$numeric_token  = $preferences->view_snapshot()['tokens']['numeric'];
		$numeric_result = $preferences->save(
			$numeric_token,
			array(
				'history_rows'       => (string) $seeded_history_rows,
				'history_days'       => (string) $seeded_history_days,
				'max_download_bytes' => (string) $seeded_max_bytes,
			),
			$lock_passthrough,
			$hide_ineligible,
			'numeric'
		);
		$assert( 'saved' === $numeric_result, 'Failed to seed numeric general settings: ' . $numeric_result );

		$email_token  = $preferences->view_snapshot()['tokens']['deployment_failure_emails'];
		$email_result = $preferences->save(
			$email_token,
			array( 'deployment_failure_emails' => '0' ),
			$lock_passthrough,
			$hide_ineligible,
			'deployment_failure_emails'
		);
		$assert( 'saved' === $email_result, 'Failed to seed deployment failure email preference: ' . $email_result );
		$assert(
			$seeded_history_rows === $preferences->history_rows()
			&& $seeded_history_days === $preferences->history_days()
			&& $seeded_max_bytes === $preferences->max_download_bytes()
			&& false === $preferences->deployment_failure_emails( true ),
			'Seeded general settings did not persist before upgrade.'
		);

		// Seed an encrypted GitHub credential through Booster's real SecretsFile.
		$secrets = $container->make( SecretsFile::class );
		$secrets->assert_managed_storage_ready();
		$credential_id  = $secrets->save_credential(
			'gh',
			null,
			array(
				'label'         => 'Self-update upgrade proof',
				'kind'          => 'classic',
				'configuration' => array(),
			),
			$fixture_token,
			true
		);
		$credential_tag = $secrets->credential_material_tag( 'gh', $credential_id );
		$assert( is_string( $credential_tag ) && '' !== $credential_tag, 'Seeded credential material tag is unavailable.' );

		// Seed a private managed release-asset plugin bound to that saved credential.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Disposable fixture owns this exact temporary plugin directory.
		$assert( mkdir( $followup_directory, 0700, true ), 'Unable to create follow-up fixture plugin directory.' );
		$followup_v1 = "<?php\n/*\nPlugin Name: RAN Booster Self-Update Follow-Up Fixture\nVersion: 1.0.0\nRequires at least: 7.0\nRequires PHP: 8.3\nUpdate URI: https://github.com/{$followup_repository}\n*/\n";
		$followup_v2 = str_replace( 'Version: 1.0.0', 'Version: 2.0.0', $followup_v1 );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Disposable fixture owns this exact temporary plugin file.
		$assert( false !== file_put_contents( $followup_directory . '/' . $followup_file, $followup_v1 ), 'Unable to write follow-up fixture v1 plugin.' );

		$zip = new ZipArchive();
		$assert( true === $zip->open( $followup_zip, ZipArchive::CREATE | ZipArchive::OVERWRITE ), 'Unable to create follow-up fixture v2 ZIP.' );
		$assert( $zip->addFromString( $followup_slug . '/' . $followup_file, $followup_v2 ), 'Unable to add follow-up fixture v2 payload to ZIP.' );
		$zip->close();

		global $wpdb;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Fixture serializes exact release configuration independently of WordPress JSON filters.
		$release_configuration = json_encode(
			array(
				'channel'       => 'stable',
				'package_root'  => $followup_slug,
				'metadata_file' => $followup_file,
			),
			JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES
		);
		$inserted              = $wpdb->insert(
			ran_booster_table_name(),
			array(
				'package'                => $followup_identifier,
				'repository'             => $followup_repository,
				'branch'                 => 'main',
				'package_type'           => 1,
				'deployment_policy'      => 'manual',
				'source'                 => 'release_asset',
				'source_revision'        => 1,
				'provider'               => 'gh',
				'provider_repository_id' => $followup_repo_id,
				'adoption_token'         => AdoptionIdentity::create( 'gh', $followup_repo_id ),
				'private'                => 1,
				'credential_id'          => $credential_id,
				'release_configuration'  => $release_configuration,
			)
		);
		$assert( 1 === $inserted, 'Failed to persist seeded managed package row.' );

		wp_clean_plugins_cache( false );
		$assert( null === activate_plugin( $followup_identifier, '', false, true ), 'Failed to activate seeded follow-up fixture plugin.' );

		// Install synthetic older-version Booster on the exact same release channel.
		$older_version = str_contains( $candidate_version, '-' ) ? '0.0.1-beta.1' : '0.0.1';
		$older_commit  = str_repeat( '0', 40 );
		$assert( version_compare( $older_version, $candidate_version, '<' ), 'Synthetic older Booster version must precede candidate version.' );
		$assert( $older_commit !== $candidate_commit, 'Synthetic older commit must differ from candidate commit.' );

		$bootstrap_path = $booster_dir . '/ran-booster.php';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Disposable fixture rewrites synthetic older plugin version in place.
		$bootstrap_source = file_get_contents( $bootstrap_path );
		if ( ! is_string( $bootstrap_source ) ) {
			throw new RuntimeException( 'Unable to read candidate ran-booster.php.' );
		}

		$header_count    = 0;
		$bootstrap_older = preg_replace(
			'/^(\s*\*\s*Version:\s*)' . preg_quote( $candidate_version, '/' ) . '(\s*)$/m',
			'${1}' . $older_version . '${2}',
			$bootstrap_source,
			-1,
			$header_count
		);
		if ( ! is_string( $bootstrap_older ) || 1 !== $header_count ) {
			throw new RuntimeException( 'Failed to replace exact Version header in synthetic older Booster.' );
		}

		$const_count     = 0;
		$bootstrap_older = preg_replace(
			"/(define\(\s*'RAN_BOOSTER_VERSION',\s*')" . preg_quote( $candidate_version, '/' ) . "('\s*\);)/",
			'${1}' . $older_version . '${2}',
			$bootstrap_older,
			-1,
			$const_count
		);
		if ( ! is_string( $bootstrap_older ) || 1 !== $const_count ) {
			throw new RuntimeException( 'Failed to replace exact RAN_BOOSTER_VERSION constant in synthetic older Booster.' );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Disposable fixture rewrites synthetic older plugin version in place.
		$assert( false !== file_put_contents( $bootstrap_path, $bootstrap_older ), 'Failed to write synthetic older ran-booster.php.' );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Disposable fixture writes canonical release provenance JSON directly.
		$older_marker_json = json_encode(
			array(
				'schema'         => 'ran-booster-core-release',
				'schema_version' => 1,
				'version'        => $older_version,
				'commit'         => $older_commit,
			),
			JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT
		) . "\n";
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Disposable fixture writes synthetic older release provenance in place.
		$assert( false !== file_put_contents( $booster_dir . '/ran-booster-release.json', $older_marker_json ), 'Failed to write synthetic older ran-booster-release.json.' );

		$older_policy = CoreSelfUpdatePolicy::detect( $bootstrap_path, $older_version, true );
		$assert( $older_policy->allows_native_discovery() && 'verified_release' === $older_policy->diagnostics()['reason'], 'Synthetic older Booster failed verified_release policy detection.' );

		update_option(
			$state_option,
			array(
				'candidate_version'         => $candidate_version,
				'candidate_commit'          => $candidate_commit,
				'candidate_digests'         => $candidate_digests,
				'candidate_zip_sha256'      => $candidate_zip_sha256,
				'older_version'             => $older_version,
				'older_commit'              => $older_commit,
				'credential_id'             => $credential_id,
				'credential_tag'            => $credential_tag,
				'followup_expected_digest'  => hash( 'sha256', $followup_v2 ),
				'previous_general_settings' => $previous_general_settings,
			),
			false
		);

		WP_CLI::success( // @phpstan-ignore class.notFound (External WP-CLI contract supplied by the installed eval-file process.)
			wp_json_encode(
				array(
					'phase'             => 'prepare',
					'older_version'     => $older_version,
					'candidate_version' => $candidate_version,
					'credential_seeded' => true,
				)
			)
		);
		return;
	}

	$state = get_option( $state_option, null );
	$assert( is_array( $state ), 'Core self-update proof state option is missing.' );
	$candidate_version        = is_string( $state['candidate_version'] ?? null ) ? $state['candidate_version'] : '';
	$candidate_commit         = is_string( $state['candidate_commit'] ?? null ) ? $state['candidate_commit'] : '';
	$candidate_digests        = is_array( $state['candidate_digests'] ?? null ) ? $state['candidate_digests'] : array();
	$candidate_zip_sha256     = is_string( $state['candidate_zip_sha256'] ?? null ) ? $state['candidate_zip_sha256'] : '';
	$older_version            = is_string( $state['older_version'] ?? null ) ? $state['older_version'] : '';
	$older_commit             = is_string( $state['older_commit'] ?? null ) ? $state['older_commit'] : '';
	$credential_id            = is_string( $state['credential_id'] ?? null ) ? $state['credential_id'] : '';
	$credential_tag           = is_string( $state['credential_tag'] ?? null ) ? $state['credential_tag'] : '';
	$followup_expected_digest = is_string( $state['followup_expected_digest'] ?? null ) ? $state['followup_expected_digest'] : '';
	$assert(
		'' !== $candidate_version && '' !== $candidate_commit && '' !== $candidate_zip_sha256
		&& '' !== $older_version && '' !== $older_commit && '' !== $credential_id
		&& '' !== $credential_tag && '' !== $followup_expected_digest && array() !== $candidate_digests,
		'Core self-update proof state option is incomplete.'
	);

	global $wp_filesystem;
	$assert( WP_Filesystem() && $wp_filesystem instanceof WP_Filesystem_Direct, 'Core self-update proof requires the direct WordPress filesystem.' );

	/**
	 * Build a controlled GitHub release + cross-host 302 HTTP filter for one target repository.
	 *
	 * @param array{
	 *   repository:string,
	 *   repo_id:int,
	 *   owner:string,
	 *   name:string,
	 *   private:bool,
	 *   tag:string,
	 *   prerelease:bool,
	 *   commit:string,
	 *   release_id:int,
	 *   asset_id:int,
	 *   asset_name:string,
	 *   archive_path:string,
	 *   archive_sha256:string,
	 *   redirect_path:string,
	 *   required_token:?string,
	 *   error_prefix:string
	 * } $config
	 * @param array{wordpress_org:int,hop1_asset:int,hop2_clean:int,blocked:int} $counts
	 * @return Closure(mixed, array<string, mixed>, string): mixed
	 */
	$make_github_release_http = static function ( array $config, array &$counts ) use ( $assert ): Closure {
		return static function ( mixed $pre, array $args, string $url ) use ( $config, &$counts, $assert ): mixed {
			unset( $pre );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Controlled HTTP fixture parses exact native URL components.
			$scheme = strtolower( (string) parse_url( $url, PHP_URL_SCHEME ) );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Controlled HTTP fixture parses exact native URL components.
			$host = parse_url( $url, PHP_URL_HOST );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Controlled HTTP fixture parses exact native URL components.
			$path = parse_url( $url, PHP_URL_PATH );
			if ( 'api.wordpress.org' === $host && '/plugins/update-check/1.1/' === $path ) {
				++$counts['wordpress_org'];
				return array(
					'body'     => (string) wp_json_encode(
						array(
							'plugins'      => array(),
							'translations' => array(),
							'no_update'    => array(),
						)
					),
					'headers'  => array(),
					'response' => array(
						'code'    => 200,
						'message' => 'OK',
					),
				);
			}
			$raw_headers   = is_array( $args['headers'] ?? null ) ? $args['headers'] : array();
			$headers_lower = array_change_key_case( $raw_headers, CASE_LOWER );
			if ( 'https' === $scheme && 'release-assets.githubusercontent.com' === $host && $config['redirect_path'] === $path ) {
				if ( true !== ( $args['stream'] ?? false ) || ! is_string( $args['filename'] ?? null ) || 0 !== ( $args['redirection'] ?? null ) ) {
					return new WP_Error( $config['error_prefix'] . '_redirect_stream_invalid' );
				}
				$assert(
					array() === array_intersect( array_keys( $headers_lower ), array( 'authorization', 'private-token', 'accept', 'x-github-api-version' ) ),
					$config['error_prefix'] . ' Hop 2 redirect retained Authorization or provider headers.'
				);
				if ( ! copy( $config['archive_path'], $args['filename'] ) ) {
					return new WP_Error( $config['error_prefix'] . '_stream_copy_failed' );
				}
				++$counts['hop2_clean'];
				return array(
					'body'     => '',
					'headers'  => array(),
					'response' => array(
						'code'    => 200,
						'message' => 'OK',
					),
					'filename' => $args['filename'],
				);
			}
			if ( 'https' !== $scheme || 'api.github.com' !== $host || ! is_string( $path ) ) {
				++$counts['blocked'];
				return new WP_Error( $config['error_prefix'] . '_network_denied' );
			}
			$base = '/repos/' . $config['repository'];
			if ( $path !== $base && '/repositories/' . $config['repo_id'] !== $path && ! str_starts_with( $path, $base . '/' ) ) {
				++$counts['blocked'];
				return new WP_Error( $config['error_prefix'] . '_repository_denied' );
			}
			if ( null !== $config['required_token'] ) {
				$assert(
					hash_equals( 'Bearer ' . $config['required_token'], (string) ( $headers_lower['authorization'] ?? '' ) ),
					$config['error_prefix'] . ' request did not authenticate with the surviving saved credential.'
				);
			}
			$release = array(
				'id'           => $config['release_id'],
				'tag_name'     => $config['tag'],
				'draft'        => false,
				'prerelease'   => $config['prerelease'],
				'immutable'    => true,
				'published_at' => '2026-12-28T00:00:00Z',
				'html_url'     => 'https://github.com/' . $config['repository'] . '/releases/tag/' . $config['tag'],
				'assets'       => array(
					array(
						'id'                   => $config['asset_id'],
						'name'                 => $config['asset_name'],
						'size'                 => filesize( $config['archive_path'] ),
						'state'                => 'uploaded',
						'digest'               => 'sha256:' . $config['archive_sha256'],
						'browser_download_url' => 'https://api.github.com' . $base . '/releases/assets/' . $config['asset_id'],
					),
				),
			);
			if ( true === ( $args['stream'] ?? false ) ) {
				if ( $path !== $base . '/releases/assets/' . $config['asset_id'] || ! is_string( $args['filename'] ?? null ) || 0 !== ( $args['redirection'] ?? null ) ) {
					return new WP_Error( $config['error_prefix'] . '_asset_stream_invalid' );
				}
				$assert(
					'application/octet-stream' === ( $headers_lower['accept'] ?? null ),
					$config['error_prefix'] . ' Hop 1 release asset request lost Accept: application/octet-stream.'
				);
				++$counts['hop1_asset'];
				return array(
					'body'     => '',
					'headers'  => array(
						'location' => 'https://release-assets.githubusercontent.com' . $config['redirect_path'],
					),
					'response' => array(
						'code'    => 302,
						'message' => 'Found',
					),
					'filename' => $args['filename'],
				);
			}
			if ( $path === $base || '/repositories/' . $config['repo_id'] === $path ) {
				$body = array(
					'id'             => $config['repo_id'],
					'name'           => $config['name'],
					'full_name'      => $config['repository'],
					'private'        => $config['private'],
					'default_branch' => 'main',
					'html_url'       => 'https://github.com/' . $config['repository'],
					'owner'          => array( 'login' => $config['owner'] ),
				);
			} elseif ( $path === $base . '/releases' ) {
				$body = array( $release );
			} elseif ( str_starts_with( $path, $base . '/releases/' ) ) {
				$body = $release;
			} elseif ( str_starts_with( $path, $base . '/commits/' ) ) {
				$assert( 'application/vnd.github.sha' === ( $args['headers']['Accept'] ?? null ), $config['error_prefix'] . ' commit lookup must accept SHA.' );
				return array(
					'body'     => $config['commit'],
					'headers'  => array(),
					'response' => array(
						'code'    => 200,
						'message' => 'OK',
					),
				);
			} else {
				++$counts['blocked'];
				return new WP_Error( $config['error_prefix'] . '_route_denied' );
			}
			return array(
				'body'     => (string) wp_json_encode( $body ),
				'headers'  => array(),
				'response' => array(
					'code'    => 200,
					'message' => 'OK',
				),
			);
		};
	};

	if ( 'upgrade' === $phase ) {
		$assert( defined( 'RAN_BOOSTER_VERSION' ) && RAN_BOOSTER_VERSION === $older_version, 'Upgrade request did not boot the synthetic older Booster version.' );
		$booted_marker = $read_marker( $booster_dir );
		$assert( $booted_marker['version'] === $older_version && $booted_marker['commit'] === $older_commit, 'Upgrade request marker does not match synthetic older Booster.' );

		$container   = require __DIR__ . '/core-container-fixture.php';
		$self_status = $container->make( CoreSelfUpdateStatus::class )->diagnostics();
		$assert(
			'enabled' === ( $self_status['effective_mode'] ?? null )
			&& 'verified_release' === ( $self_status['reason'] ?? null )
			&& 'active' === ( $self_status['updater_state'] ?? null ),
			'Synthetic older Booster did not activate native Core self-update discovery: ' . (string) wp_json_encode( $self_status )
		);

		$counts = array(
			'wordpress_org' => 0,
			'hop1_asset'    => 0,
			'hop2_clean'    => 0,
			'blocked'       => 0,
		);
		$http   = $make_github_release_http(
			array(
				'repository'     => 'RocketsAreNostalgic/ran-booster',
				'repo_id'        => 1319710173,
				'owner'          => 'RocketsAreNostalgic',
				'name'           => 'ran-booster',
				'private'        => false,
				'tag'            => 'v' . $candidate_version,
				'prerelease'     => str_contains( $candidate_version, '-' ),
				'commit'         => $candidate_commit,
				'release_id'     => 991001,
				'asset_id'       => 991002,
				'asset_name'     => 'ran-booster-' . $candidate_version . '.zip',
				'archive_path'   => $candidate_zip,
				'archive_sha256' => $candidate_zip_sha256,
				'redirect_path'  => '/github-production-release-asset/ran-booster-candidate.zip',
				'required_token' => null,
				'error_prefix'   => 'self_update',
			),
			$counts
		);

		add_filter( 'pre_http_request', $http, PHP_INT_MIN, 3 );
		try {
			delete_site_transient( 'update_plugins' );
			wp_update_plugins();
			$updates = get_site_transient( 'update_plugins' );
			$offer   = is_object( $updates ) && isset( $updates->response['ran-booster/ran-booster.php'] ) ? $updates->response['ran-booster/ran-booster.php'] : null;
			if ( is_array( $offer ) ) {
				$offer = (object) $offer;
			}
			$assert( is_object( $offer ) && ( $offer->new_version ?? null ) === $candidate_version, 'WordPress did not receive the candidate Core self-update offer.' );

			$post_check_status = $container->make( CoreSelfUpdateStatus::class )->diagnostics();
			$offered_version   = $post_check_status['offered_version'] ?? null;
			$assert( is_string( $offered_version ) && hash_equals( $candidate_version, $offered_version ), 'CoreSelfUpdateStatus did not surface the candidate offered version.' );

			// Execute WordPress's native single-item plugin upgrader path (leaves active plugin active).
			$bulk_result = ( new Plugin_Upgrader( new Bulk_Plugin_Upgrader_Skin() ) )->bulk_upgrade(
				array( 'ran-booster/ran-booster.php' ),
				array( 'clear_update_cache' => false )
			);
			$assert(
				is_array( $bulk_result ) && is_array( $bulk_result['ran-booster/ran-booster.php'] ?? null ),
				'Native WordPress Plugin_Upgrader failed to upgrade Booster in place: ' . (string) wp_json_encode( $bulk_result )
			);
		} finally {
			remove_filter( 'pre_http_request', $http, PHP_INT_MIN );
		}

		$assert( 1 === $counts['hop1_asset'] && 1 === $counts['hop2_clean'], 'Core self-update did not download the candidate ZIP cleanly across the 302 redirect.' );
		$upgraded_data   = get_plugin_data( $booster_dir . '/ran-booster.php', false, false );
		$upgraded_marker = $read_marker( $booster_dir );
		$assert( ( $upgraded_data['Version'] ?? '' ) === $candidate_version, 'Upgraded Booster plugin header version does not match candidate.' );
		$assert( $upgraded_marker['version'] === $candidate_version && $upgraded_marker['commit'] === $candidate_commit, 'Upgraded Booster release marker does not match candidate.' );
		$assert( $read_digests( $booster_dir, $manifest_files ) === $candidate_digests, 'Upgraded Booster file digests do not match original candidate snapshot.' );
		$assert( is_plugin_active( 'ran-booster/ran-booster.php' ), 'Native single-item upgrade deactivated Booster.' );

		WP_CLI::success( // @phpstan-ignore class.notFound (External WP-CLI contract supplied by the installed eval-file process.)
			wp_json_encode(
				array(
					'phase'             => 'upgrade',
					'from_version'      => $older_version,
					'to_version'        => $candidate_version,
					'hop1_asset'        => $counts['hop1_asset'],
					'hop2_clean'        => $counts['hop2_clean'],
					'booster_is_active' => true,
				)
			)
		);
		return;
	}

	// Phase 3: `verify` in a brand-new PHP process running the newly upgraded candidate Booster.
	$assert( defined( 'RAN_BOOSTER_VERSION' ) && RAN_BOOSTER_VERSION === $candidate_version, 'Fresh post-upgrade process did not boot the candidate Booster version.' );
	$assert( is_plugin_active( 'ran-booster/ran-booster.php' ), 'Booster is not active in fresh post-upgrade request.' );
	$verified_marker = $read_marker( $booster_dir );
	$assert( $verified_marker['version'] === $candidate_version && $verified_marker['commit'] === $candidate_commit, 'Post-upgrade release marker changed after shutdown.' );
	$assert( $read_digests( $booster_dir, $manifest_files ) === $candidate_digests, 'Post-upgrade Booster file digests changed after shutdown.' );

	$container      = require __DIR__ . '/core-container-fixture.php';
	$self_status    = $container->make( CoreSelfUpdateStatus::class )->diagnostics();
	$marker_version = $self_status['marker_version'] ?? null;
	$marker_commit  = $self_status['marker_commit'] ?? null;
	$assert(
		'enabled' === ( $self_status['effective_mode'] ?? null )
		&& 'verified_release' === ( $self_status['reason'] ?? null )
		&& is_string( $marker_version ) && hash_equals( $candidate_version, $marker_version )
		&& is_string( $marker_commit ) && hash_equals( $candidate_commit, $marker_commit )
		&& 'active' === ( $self_status['updater_state'] ?? null ),
		'Post-upgrade CoreSelfUpdateStatus is not healthy: ' . (string) wp_json_encode( $self_status )
	);

	// 1. Verify seeded general settings survived intact.
	$preferences = new GeneralPreferenceStore();
	$assert(
		$seeded_history_rows === $preferences->history_rows()
		&& $seeded_history_days === $preferences->history_days()
		&& $seeded_max_bytes === $preferences->max_download_bytes()
		&& false === $preferences->deployment_failure_emails( true ),
		'Seeded general settings did not survive Booster self-update.'
	);

	// 2. Verify seeded encrypted credential survived intact and still decrypts cleanly.
	$secrets = $container->make( SecretsFile::class );
	$secrets->assert_managed_storage_ready();
	$credential_material = $secrets->credentials_for( 'gh' )->credential_material( $credential_id );
	$assert(
		is_array( $credential_material )
		&& 'Self-update upgrade proof' === ( $credential_material['label'] ?? null )
		&& is_string( $credential_material['secret'] ?? null )
		&& hash_equals( $fixture_token, $credential_material['secret'] ),
		'Seeded encrypted credential did not survive Booster self-update.'
	);
	$assert( $credential_tag === $secrets->credential_material_tag( 'gh', $credential_id ), 'Seeded credential material tag changed after Booster self-update.' );

	// 3. Verify seeded managed package survived intact and its native release target activated.
	$plugins        = $container->make( PluginRepository::class );
	$seeded_package = $plugins->booster_plugin_from_file( $followup_identifier );
	$assert(
		PackageSource::RELEASE_ASSET === $seeded_package->get_source()
		&& $followup_repository === (string) $seeded_package->get_repository()
		&& '1.0.0' === $seeded_package->get_version()
		&& $credential_id === $seeded_package->get_credential_id()
		&& is_plugin_active( $followup_identifier ),
		'Seeded managed package did not survive Booster self-update intact.'
	);
	$registrar       = $container->make( ManagedReleaseTargetRegistrar::class );
	$followup_target = $registrar->target( 'plugin', $followup_identifier );
	$assert( $followup_target instanceof RepositoryReleaseNativeTarget && $followup_target->status()->active, 'Upgraded Booster did not activate the surviving managed package release target.' );

	// 4. Prove the upgraded Booster can check, authenticate, download (cross-host 302), and install a follow-up update.
	$followup_zip_sha256 = hash_file( 'sha256', $followup_zip );
	if ( ! is_string( $followup_zip_sha256 ) ) {
		throw new RuntimeException( 'Unable to hash follow-up fixture v2 ZIP.' );
	}
	$followup_counts = array(
		'wordpress_org' => 0,
		'hop1_asset'    => 0,
		'hop2_clean'    => 0,
		'blocked'       => 0,
	);
	$followup_http   = $make_github_release_http(
		array(
			'repository'     => $followup_repository,
			'repo_id'        => (int) $followup_repo_id,
			'owner'          => 'ran-booster-c4',
			'name'           => $followup_slug,
			'private'        => true,
			'tag'            => 'v2.0.0',
			'prerelease'     => false,
			'commit'         => str_repeat( 'c', 40 ),
			'release_id'     => 992001,
			'asset_id'       => 992002,
			'asset_name'     => basename( $followup_zip ),
			'archive_path'   => $followup_zip,
			'archive_sha256' => $followup_zip_sha256,
			'redirect_path'  => '/github-production-release-asset/' . $followup_slug . '.zip',
			'required_token' => $fixture_token,
			'error_prefix'   => 'followup',
		),
		$followup_counts
	);

	add_filter( 'pre_http_request', $followup_http, PHP_INT_MIN, 3 );
	try {
		delete_site_transient( 'update_plugins' );
		wp_update_plugins();
		$updates = get_site_transient( 'update_plugins' );
		$offer   = is_object( $updates ) && isset( $updates->response[ $followup_identifier ] ) ? $updates->response[ $followup_identifier ] : null;
		if ( is_array( $offer ) ) {
			$offer = (object) $offer;
		}
		$assert( is_object( $offer ) && '2.0.0' === ( $offer->new_version ?? null ), 'Upgraded Booster did not discover follow-up plugin v2.0.0 offer.' );

		$followup_result = ( new Plugin_Upgrader( new Bulk_Plugin_Upgrader_Skin() ) )->bulk_upgrade(
			array( $followup_identifier ),
			array( 'clear_update_cache' => false )
		);
		$assert(
			is_array( $followup_result ) && is_array( $followup_result[ $followup_identifier ] ?? null ),
			'Upgraded Booster failed to install follow-up plugin update: ' . (string) wp_json_encode( $followup_result )
		);
	} finally {
		remove_filter( 'pre_http_request', $followup_http, PHP_INT_MIN );
	}

	$assert( 1 === $followup_counts['hop1_asset'] && 1 === $followup_counts['hop2_clean'], 'Follow-up update did not exercise authenticated Hop 1 and stripped Hop 2 302 download.' );
	$followup_version = get_plugin_data( $followup_directory . '/' . $followup_file, false, false )['Version'] ?? '';
	$assert( '2.0.0' === $followup_version, 'Follow-up plugin version did not advance to 2.0.0.' );
	$assert( hash_equals( $followup_expected_digest, (string) hash_file( 'sha256', $followup_directory . '/' . $followup_file ) ), 'Follow-up plugin digest does not match v2.0.0 payload.' );
	$assert( is_plugin_active( $followup_identifier ), 'Follow-up plugin did not remain active after native update.' );

	WP_CLI::success( // @phpstan-ignore class.notFound (External WP-CLI contract supplied by the installed eval-file process.)
		wp_json_encode(
			array(
				'phase'               => 'verify',
				'booster_version'     => $candidate_version,
				'settings_survived'   => true,
				'credential_survived' => true,
				'package_survived'    => true,
				'followup_updated_to' => $followup_version,
				'followup_hop1_auth'  => $followup_counts['hop1_asset'],
				'followup_hop2_clean' => $followup_counts['hop2_clean'],
			)
		)
	);
} )();
