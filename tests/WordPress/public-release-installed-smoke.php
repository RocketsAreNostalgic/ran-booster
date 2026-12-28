<?php

// Real installed Core facade, public updater API, controlled GitHub responses.

use RAN\AddOn\ReleaseTracking\NativeProspectiveReleaseFacade;
use RAN\Internal\ReleaseManagement\ProspectiveReleaseCandidateReader;
use RAN\Secrets\SecretsFile;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;

$ran_booster_assert       = static function ( bool $condition, string $message ): void {
	if ( ! $condition ) {
		// Diagnostic exception is consumed by the disposable CLI proof, not rendered as HTML.
		throw new RuntimeException( $message ); }
};
$ran_booster_site         = realpath( (string) getenv( 'RAN_BOOSTER_WORDPRESS_PATH' ) );
$ran_booster_archive_root = realpath( (string) getenv( 'RAN_BOOSTER_RELEASE_CAPABILITY_ARCHIVE_ROOT' ) );
if ( ! ( defined( 'WP_CLI' ) && WP_CLI && current_user_can( 'manage_options' )
	&& '1' === getenv( 'RAN_BOOSTER_RELEASE_CAPABILITY_TEST_DISPOSABLE' )
	&& false !== $ran_booster_site && rtrim( ABSPATH, '/' ) === $ran_booster_site
	&& WP_CONTENT_DIR === $ran_booster_site . '/wp-content' && WP_PLUGIN_DIR === $ran_booster_site . '/wp-content/plugins'
	&& get_theme_root() === $ran_booster_site . '/wp-content/themes' && 'http://localhost' === get_option( 'siteurl' )
	&& is_file( $ran_booster_site . '/.ran-booster-disposable-test-site' ) && ! is_link( $ran_booster_site . '/.ran-booster-disposable-test-site' ) ) ) {
	throw new RuntimeException( 'Public release proof requires the exact marked CI site.' );
}
// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Disposable fixture owns exact native files, streams and cleanup paths; WordPress filesystem abstraction would change the proof.
$ran_booster_marker = file_get_contents( $ran_booster_site . '/.ran-booster-disposable-test-site' );
if ( ! is_string( $ran_booster_marker ) || 'RAN Booster disposable test site' !== trim( $ran_booster_marker ) || false === $ran_booster_archive_root ) {
	throw new RuntimeException( 'Public release proof requires the exact marked CI site.' );
}
foreach ( array( $ran_booster_site, WP_CONTENT_DIR, WP_PLUGIN_DIR, get_theme_root(), WP_PLUGIN_DIR . '/ran-booster', $ran_booster_archive_root ) as $ran_booster_root ) {
	$ran_booster_assert( ! is_link( $ran_booster_root ) && realpath( $ran_booster_root ) === $ran_booster_root, 'Public release proof refuses shared roots.' );
}
require_once ABSPATH . 'wp-admin/includes/plugin.php';
require_once ABSPATH . 'wp-admin/includes/theme.php';
require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
global $wp_filesystem;
$ran_booster_assert( ! defined( 'FS_METHOD' ) && ! isset( $wp_filesystem ), 'Public release proof requires an unconfigured direct WordPress filesystem.' );
$ran_booster_container = require __DIR__ . '/core-container-fixture.php';
$ran_booster_facade    = $ran_booster_container->make( NativeProspectiveReleaseFacade::class );
$ran_booster_reader    = $ran_booster_container->make( ProspectiveReleaseCandidateReader::class );
$ran_booster_secrets   = $ran_booster_container->make( SecretsFile::class );
// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolated fixture deliberately controls this WordPress global to exercise the real runtime boundary.
$plugins            = $ran_booster_container->make( PluginRepository::class );
$ran_booster_themes = $ran_booster_container->make( ThemeRepository::class );
require_once __DIR__ . '/disposable-management-cleanup.php';

$ran_booster_counts         = array(
	'http'       => 0,
	'http_bytes' => 0,
	'zip'        => 0,
	'zip_bytes'  => 0,
);
$ran_booster_streams        = array();
$ran_booster_fixtures       = array();
$ran_booster_measurements   = array();
$ran_booster_selected_theme = get_stylesheet();
$ran_booster_redirect_token = 'ghp_' . str_repeat( 'a', 36 );
$ran_booster_redirect       = new class() {
	public string $mode     = 'normal';
	public int $hop1_assets = 0;
	public int $hop1_auth   = 0;
	public int $hop2_clean  = 0;
	public int $chain_hops  = 0;
	/** @var list<string> */
	public array $blocked_streams = array();

	public function start( string $mode ): void {
		$this->mode        = $mode;
		$this->hop1_assets = 0;
		$this->chain_hops  = 0;
	}
};
// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolated fixture deliberately controls this WordPress global to exercise the real runtime boundary.
foreach ( array( 'plugin', 'theme' ) as $type ) {
	$ran_booster_slug      = 'ran-booster-c4-prospective-' . $type;
	$ran_booster_directory = ( 'plugin' === $type ? WP_PLUGIN_DIR : get_theme_root() ) . '/' . $ran_booster_slug;
	$ran_booster_assert( ! file_exists( $ran_booster_directory ) && ! is_link( $ran_booster_directory ), 'Prospective target already exists.' );
	$ran_booster_repository = 'ran-booster-c4/' . $ran_booster_slug;
	$ran_booster_metadata   = 'plugin' === $type ? $ran_booster_slug . '.php' : 'style.css';
	$ran_booster_contents   = 'plugin' === $type
		? "<?php\n/*\nPlugin Name: C4 prospective plugin\nVersion: 2.0.0\nRequires at least: 7.0\nRequires PHP: 8.2\nUpdate URI: https://github.com/$ran_booster_repository\n*/\n"
		: "/*\nTheme Name: C4 prospective theme\nVersion: 2.0.0\nRequires at least: 7.0\nRequires PHP: 8.2\nUpdate URI: https://github.com/$ran_booster_repository\n*/\n";
	$ran_booster_archive    = $ran_booster_archive_root . '/' . $ran_booster_slug . '.zip';
	$ran_booster_assert( ! file_exists( $ran_booster_archive ) && ! is_link( $ran_booster_archive ), 'Prospective archive already exists.' );
	$ran_booster_zip = new ZipArchive();
	$ran_booster_assert( true === $ran_booster_zip->open( $ran_booster_archive, ZipArchive::CREATE ), 'Cannot create prospective ZIP.' );
	$ran_booster_zip->addFromString( $ran_booster_slug . '/' . $ran_booster_metadata, $ran_booster_contents );
	if ( 'theme' === $type ) {
		$ran_booster_zip->addFromString( $ran_booster_slug . '/index.php', '<?php' ); }
	$ran_booster_zip->close();
	$ran_booster_fixtures[ $type ] = array(
		'slug'       => $ran_booster_slug,
		'directory'  => $ran_booster_directory,
		'repository' => $ran_booster_repository,
		'metadata'   => $ran_booster_metadata,
		'archive'    => $ran_booster_archive,
		'contents'   => $ran_booster_contents,
	);
}
// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- Preserve the WordPress callback argument positions; the fixture uses only the arguments needed for its controlled result.
$ran_booster_http = static function ( mixed $pre, array $args, string $url ) use ( &$ran_booster_counts, &$ran_booster_streams, $ran_booster_redirect, $ran_booster_fixtures, $ran_booster_redirect_token, $ran_booster_assert ): mixed {
	// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Controlled HTTP fixture parses exact native URL components; retain native return and failure semantics.
	$scheme = strtolower( (string) parse_url( $url, PHP_URL_SCHEME ) );
	// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Controlled HTTP fixture parses exact native URL components; retain native return and failure semantics.
	$path = parse_url( $url, PHP_URL_PATH );
	// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Controlled HTTP fixture parses exact native URL components; retain native return and failure semantics.
	$host          = parse_url( $url, PHP_URL_HOST );
	$raw_headers   = is_array( $args['headers'] ?? null ) ? $args['headers'] : array();
	$headers_lower = array_change_key_case( $raw_headers, CASE_LOWER );
	if ( 'https' === $scheme && 'release-assets.githubusercontent.com' === $host ) {
		if ( true !== ( $args['stream'] ?? false ) || ! is_string( $args['filename'] ?? null ) || 0 !== ( $args['redirection'] ?? null ) ) {
			return new WP_Error( 'c4_redirect_stream_invalid' );
		}
		$ran_booster_assert(
			array() === array_intersect( array_keys( $headers_lower ), array( 'authorization', 'private-token', 'accept', 'x-github-api-version' ) ),
			'Cross-host release redirect retained Authorization or provider headers on Hop 2.'
		);
		++$ran_booster_counts['http'];
		if ( is_string( $path ) && 1 === preg_match( '/\A\/github-production-release-asset\/hop\/([1-9][0-9]*)\z/D', $path, $hop_match ) ) {
			++$ran_booster_redirect->chain_hops;
			return array(
				'body'     => '',
				'headers'  => array(
					'location' => 'https://release-assets.githubusercontent.com/github-production-release-asset/hop/' . ( (int) $hop_match[1] + 1 ),
				),
				'response' => array(
					'code'    => 302,
					'message' => 'Found',
				),
				'filename' => $args['filename'],
			);
		}
		foreach ( $ran_booster_fixtures as $ran_booster_fixture ) {
			if ( '/github-production-release-asset/' . $ran_booster_fixture['slug'] . '.zip' !== $path ) {
				continue;
			}
			if ( ! copy( $ran_booster_fixture['archive'], $args['filename'] ) ) {
				return new WP_Error( 'c4_stream_invalid' );
			}
			$ran_booster_streams[] = $args['filename'];
			++$ran_booster_counts['zip'];
			$ran_booster_counts['zip_bytes'] += filesize( $ran_booster_fixture['archive'] );
			++$ran_booster_redirect->hop2_clean;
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
		return new WP_Error( 'c4_redirect_route_invalid' );
	}
	if ( 'https' !== $scheme || 'api.github.com' !== $host ) {
		if ( true === ( $args['stream'] ?? false ) ) {
			$ran_booster_redirect->blocked_streams[] = $scheme . '://' . ( is_string( $host ) ? $host : '' );
		}
		return new WP_Error( 'c4_external_http_denied' );
	}
	foreach ( $ran_booster_fixtures as $type => $ran_booster_fixture ) {
		$repo = $ran_booster_fixture['repository'];
		$base = '/repos/' . $repo;
		$id   = 'plugin' === $type ? 951001 : 951002;
		if ( '/repositories/' . $id !== $path && $path !== $base && ! str_starts_with( (string) $path, $base . '/' ) ) {
			continue; }
		++$ran_booster_counts['http'];
		$release = array(
			'id'           => 42,
			'tag_name'     => 'v2.0.0',
			'draft'        => false,
			'prerelease'   => false,
			'immutable'    => true,
			'published_at' => '2026-09-06T00:00:00Z',
			'html_url'     => 'https://github.com/' . $repo . '/releases/tag/v2.0.0',
			'assets'       => array(
				array(
					'id'     => 43,
					'name'   => basename( $ran_booster_fixture['archive'] ),
					'state'  => 'uploaded',
					'size'   => filesize( $ran_booster_fixture['archive'] ),
					'digest' => 'sha256:' . hash_file( 'sha256', $ran_booster_fixture['archive'] ),
				),
			),
		);
		if ( true === ( $args['stream'] ?? false ) ) {
			if ( $path !== $base . '/releases/assets/43' || ! is_string( $args['filename'] ?? null ) || 0 !== ( $args['redirection'] ?? null ) ) {
				return new WP_Error( 'c4_stream_invalid' ); }
			++$ran_booster_redirect->hop1_assets;
			$ran_booster_assert(
				'application/octet-stream' === ( $headers_lower['accept'] ?? null ),
				'Hop 1 release asset request lost Accept: application/octet-stream.'
			);
			if ( 'auth' === $ran_booster_redirect->mode ) {
				$ran_booster_assert(
					hash_equals( 'Bearer ' . $ran_booster_redirect_token, (string) ( $headers_lower['authorization'] ?? '' ) ),
					'Authenticated Hop 1 release asset request did not send Authorization.'
				);
				++$ran_booster_redirect->hop1_auth;
			}
			$ran_booster_streams[] = $args['filename'];
			$location              = match ( $ran_booster_redirect->mode ) {
				'http_downgrade' => 'http://release-assets.githubusercontent.com/github-production-release-asset/' . $ran_booster_fixture['slug'] . '.zip',
				'loopback_ip'    => 'https://127.0.0.1/github-production-release-asset/' . $ran_booster_fixture['slug'] . '.zip',
				'too_many_hops'  => 'https://release-assets.githubusercontent.com/github-production-release-asset/hop/1',
				default          => 'https://release-assets.githubusercontent.com/github-production-release-asset/' . $ran_booster_fixture['slug'] . '.zip',
			};
			return array(
				'body'     => '',
				'headers'  => array(
					'location' => $location,
				),
				'response' => array(
					'code'    => 302,
					'message' => 'Found',
				),
				'filename' => $args['filename'],
			);
		} elseif ( $path === $base || '/repositories/' . $id === $path ) {
			$body = wp_json_encode(
				array(
					'id'             => $id,
					'name'           => $ran_booster_fixture['slug'],
					'full_name'      => $repo,
					'private'        => 'auth' === $ran_booster_redirect->mode,
					'default_branch' => 'main',
					'html_url'       => 'https://github.com/' . $repo,
					'owner'          => array( 'login' => 'ran-booster-c4' ),
				)
			);
		} elseif ( $path === $base . '/releases' ) {
			$body = wp_json_encode( array( $release ) );
		} elseif ( $path === $base . '/releases/42' || $path === $base . '/releases/tags/v2.0.0' ) {
			$body = wp_json_encode( $release );
		} elseif ( is_string( $path ) && str_starts_with( $path, $base . '/commits/' ) ) {
			$body = 'application/vnd.github.sha' === ( $args['headers']['Accept'] ?? null ) ? str_repeat( 'a', 40 ) : false;
		} else {
			return new WP_Error( 'c4_route_invalid' ); }
		if ( ! is_string( $body ) ) {
			throw new RuntimeException( 'The public release fixture response could not be encoded.' );
		}
		$ran_booster_counts['http_bytes'] += strlen( $body );
		return array(
			'body'     => $body,
			'headers'  => array(),
			'response' => array(
				'code'    => 200,
				'message' => 'OK',
			),
			'filename' => $args['filename'] ?? null,
		);
	}
	return new WP_Error( 'c4_repository_invalid' );
};
add_filter( 'pre_http_request', $ran_booster_http, PHP_INT_MIN, 3 );
$ran_booster_clean_streams = static function () use ( &$ran_booster_streams, $ran_booster_assert ): void {
	foreach ( $ran_booster_streams as $path ) {
		$ran_booster_assert( ! file_exists( $path ) && ! is_link( $path ), 'Public updater retained an acquired ZIP.' ); }
};
$ran_booster_successful    = static function ( RAN\AddOn\ReleaseTracking\ProspectiveReleaseResult $ran_booster_result, string $code ) use ( $ran_booster_assert, &$ran_booster_counts ): void {
	$ran_booster_assert( $ran_booster_result->successful() && $code === $ran_booster_result->code(), 'Public prospective result: ' . $ran_booster_result->code() . ', expected ' . $code . '; ZIP downloads so far: ' . $ran_booster_counts['zip'] );
};
try {
	// Authenticated cross-host 302 proof: Hop 1 sends Authorization to api.github.com; Hop 2 strips it on release-assets.githubusercontent.com.
	$ran_booster_redirect->start( 'auth' );
	$ran_booster_secrets->with_temporary_credential(
		'gh',
		array(
			'label'         => 'Redirect proof',
			'kind'          => 'classic',
			'configuration' => array(),
		),
		$ran_booster_redirect_token,
		static function ( string $ran_booster_credential_id ) use ( $ran_booster_facade, $ran_booster_fixtures, $ran_booster_successful, $ran_booster_assert, $ran_booster_clean_streams, $ran_booster_redirect ): void {
			$ran_booster_auth_request    = array(
				'provider'      => 'gh',
				'repository'    => $ran_booster_fixtures['plugin']['repository'],
				'credential_id' => $ran_booster_credential_id,
				'branch'        => 'main',
			);
			$ran_booster_auth_inspection = $ran_booster_facade->inspect( 'plugin', $ran_booster_auth_request, '42', 'v2.0.0', 'stable' );
			$ran_booster_successful( $ran_booster_auth_inspection, 'release_ready' );
			$ran_booster_assert( 1 === $ran_booster_redirect->hop1_auth && 1 === $ran_booster_redirect->hop2_clean, 'Authenticated 302 proof did not exercise Hop 1 Authorization and stripped Hop 2.' );
			$ran_booster_clean_streams();
		}
	);
	// Negative controls on the exact same installed pipeline: http:// downgrade, loopback IP, and >5 redirect hops all fail closed.
	foreach ( array( 'http_downgrade', 'loopback_ip', 'too_many_hops' ) as $ran_booster_negative_mode ) {
		$ran_booster_zip_before = $ran_booster_counts['zip'];
		$ran_booster_redirect->start( $ran_booster_negative_mode );
		$ran_booster_negative_request = array(
			'provider'      => 'gh',
			'repository'    => $ran_booster_fixtures['plugin']['repository'],
			'credential_id' => '',
			'branch'        => 'main',
		);
		$ran_booster_negative_result  = $ran_booster_facade->inspect( 'plugin', $ran_booster_negative_request, '42', 'v2.0.0', 'stable' );
		$ran_booster_assert( ! $ran_booster_negative_result->successful(), 'Blocked redirect mode ' . $ran_booster_negative_mode . ' unexpectedly succeeded.' );
		$ran_booster_assert( 1 === $ran_booster_redirect->hop1_assets, 'Blocked redirect mode ' . $ran_booster_negative_mode . ' did not reach Hop 1 asset download.' );
		$ran_booster_assert( $ran_booster_counts['zip'] === $ran_booster_zip_before && array() === $ran_booster_redirect->blocked_streams, 'Blocked redirect mode ' . $ran_booster_negative_mode . ' downloaded a ZIP or streamed to blocked hosts: ' . implode( ', ', $ran_booster_redirect->blocked_streams ) );
		if ( 'too_many_hops' === $ran_booster_negative_mode ) {
			$ran_booster_assert( 5 === $ran_booster_redirect->chain_hops, 'Redirect hop cap did not stop cleanly after 5 redirects.' );
		}
		$ran_booster_clean_streams();
	}
	$ran_booster_redirect->start( 'normal' );
	// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolated fixture deliberately controls this WordPress global to exercise the real runtime boundary.
	foreach ( $ran_booster_fixtures as $type => $ran_booster_fixture ) {
		$ran_booster_request = array(
			'provider'      => 'gh',
			'repository'    => $ran_booster_fixture['repository'],
			'credential_id' => '',
			'branch'        => 'main',
		);
		$ran_booster_before  = $ran_booster_counts;
		$ran_booster_list    = $ran_booster_reader->read( $type, $ran_booster_request, 'stable' );
		$ran_booster_successful( $ran_booster_list, 'release_candidates_available' );
		$ran_booster_assert( $wp_filesystem instanceof WP_Filesystem_Direct, 'Core did not establish the direct WordPress filesystem for release operations.' );
		$ran_booster_assert( '42' === ( $ran_booster_list->data()['candidates'][0]['release_id'] ?? null ) && $ran_booster_counts['zip'] === $ran_booster_before['zip'], 'Listing lost exact identity or downloaded a ZIP.' );
		$ran_booster_inspection = $ran_booster_facade->inspect( $type, $ran_booster_request, '42', 'v2.0.0', 'stable' );
		$ran_booster_successful( $ran_booster_inspection, 'release_ready' );
		$ran_booster_fingerprint = $ran_booster_inspection->data()['fingerprint'] ?? '';
		$ran_booster_assert( 1 === preg_match( '/\Av2:[a-f0-9]{64}\z/D', $ran_booster_fingerprint ) && $ran_booster_counts['zip'] === $ran_booster_before['zip'] + 1, 'Inspection did not verify exactly one ZIP.' );
		$ran_booster_clean_streams();
		$ran_booster_identifier = 'plugin' === $type ? $ran_booster_fixture['slug'] . '/' . $ran_booster_fixture['metadata'] : $ran_booster_fixture['slug'];
		$ran_booster_veto       = static fn (): WP_Error => new WP_Error( 'c4_post_acquisition_veto' );
		add_filter( 'upgrader_pre_install', $ran_booster_veto, PHP_INT_MIN, 2 ); // @phpstan-ignore arguments.count (WordPress supplies the documented hook arguments; this controlled callback deliberately consumes only the needed subset.)
		try {
			$ran_booster_failed = $ran_booster_facade->install( $type, $ran_booster_request, '42', 'v2.0.0', $ran_booster_fingerprint, 'stable' ); } finally {
			remove_filter( 'upgrader_pre_install', $ran_booster_veto, PHP_INT_MIN ); }
			$ran_booster_assert( ! $ran_booster_failed->successful() && $ran_booster_counts['zip'] === $ran_booster_before['zip'] + 2 && ! file_exists( $ran_booster_fixture['directory'] ) && ! is_link( $ran_booster_fixture['directory'] ), 'Post-acquisition failure mutated or reused inspection bytes.' );
			global $wpdb;
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The table name comes from the trusted Core table helper; package and type values use placeholders.
			$ran_booster_assert( '0' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . ran_booster_table_name() . ' WHERE package = %s AND package_type = %d', $ran_booster_identifier, 'plugin' === $type ? 1 : 2 ) ), 'Failed first install adopted a package record.' );
			// phpcs:ignore WordPress.PHP.YodaConditions.NotYoda -- Capture the expected fixture value before WordPress filters can mutate global test state.
			$ran_booster_assert( $ran_booster_selected_theme === get_stylesheet() && ! ( 'plugin' === $type && is_plugin_active( $ran_booster_identifier ) ), 'Failed first install changed activation.' );
			$ran_booster_clean_streams();
			// A failure that changed nothing leaves no custody behind: the same reviewed release installs on retry.
			$ran_booster_result = $ran_booster_facade->install( $type, $ran_booster_request, '42', 'v2.0.0', $ran_booster_fingerprint, 'stable' );
			$ran_booster_successful( $ran_booster_result, 'installed' );
			$ran_booster_assert( $ran_booster_counts['zip'] === $ran_booster_before['zip'] + 3, 'Installation must acquire exactly one fresh ZIP without pre-inspection.' );
			$ran_booster_assert( hash_equals( hash( 'sha256', $ran_booster_fixture['contents'] ), (string) hash_file( 'sha256', $ran_booster_fixture['directory'] . '/' . $ran_booster_fixture['metadata'] ) ), 'Installed prospective bytes differ from the verified ZIP.' );
			// phpcs:ignore WordPress.PHP.YodaConditions.NotYoda -- Capture the expected fixture value before WordPress filters can mutate global test state.
			$ran_booster_assert( $ran_booster_selected_theme === get_stylesheet() && ! ( 'plugin' === $type && is_plugin_active( $ran_booster_identifier ) ), 'New prospective target became active.' );
			$ran_booster_package = 'plugin' === $type ? $plugins->booster_plugin_from_file( $ran_booster_identifier ) : $ran_booster_themes->booster_theme_from_stylesheet( $ran_booster_identifier );
			$ran_booster_assert( '2.0.0' === $ran_booster_package->get_version() && RAN\PackageSource::RELEASE_ASSET === $ran_booster_package->get_source(), 'Successful prospective install was not adopted exactly.' );
			$ran_booster_clean_streams();
			$ran_booster_picker_proof = require __DIR__ . '/core-published-adoption-proof.php';
			$ran_booster_picker_proof( $ran_booster_container, $type, $ran_booster_identifier, $ran_booster_package->get_source_revision(), $ran_booster_request, $ran_booster_archive_root, $ran_booster_assert );
			$ran_booster_assert( $ran_booster_counts['zip'] === $ran_booster_before['zip'] + 3, 'Picker listings or missing-digest inspection acquired a ZIP.' );
			$ran_booster_measurements[ $type ] = array_map( static fn ( string $key ): int => $ran_booster_counts[ $key ] - $ran_booster_before[ $key ], array_keys( $ran_booster_counts ) );
	}
	$ran_booster_assert(
		7 === $ran_booster_redirect->hop2_clean && array() === $ran_booster_redirect->blocked_streams,
		'Installed release proof completed ' . $ran_booster_redirect->hop2_clean . ' of 7 cross-host 302 downloads; blocked streams: ' . implode( ', ', $ran_booster_redirect->blocked_streams )
	);
} finally {
	remove_filter( 'pre_http_request', $ran_booster_http, PHP_INT_MIN );
	// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolated fixture deliberately controls this WordPress global to exercise the real runtime boundary.
	foreach ( $ran_booster_fixtures as $type => $ran_booster_fixture ) {
		$ran_booster_identifier = 'plugin' === $type ? $ran_booster_fixture['slug'] . '/' . $ran_booster_fixture['metadata'] : $ran_booster_fixture['slug'];
		$ran_booster_assert( ! is_link( $ran_booster_fixture['directory'] ), 'Prospective cleanup refuses a replaced target.' );
		if ( is_dir( $ran_booster_fixture['directory'] ) ) {
			ran_booster_cleanup_fixture_management( 'plugin' === $type ? $plugins : $ran_booster_themes, $ran_booster_identifier );
			$ran_booster_removed = 'plugin' === $type ? delete_plugins( array( $ran_booster_identifier ) ) : delete_theme( $ran_booster_identifier );
			$ran_booster_assert( ! is_wp_error( $ran_booster_removed ) && false !== $ran_booster_removed && ! file_exists( $ran_booster_fixture['directory'] ), 'Prospective fixture cleanup failed.' );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Disposable fixture owns exact native files, streams and cleanup paths; WordPress filesystem abstraction would change the proof.
		$ran_booster_assert( unlink( $ran_booster_fixture['archive'] ), 'Prospective archive cleanup failed.' );
	}
}
WP_CLI::success( // @phpstan-ignore class.notFound (External WP-CLI contract supplied by the installed eval-file process, outside the Composer-locked WordPress dependencies.)
	wp_json_encode(
		array(
			'public_github_prospective' => $ran_booster_measurements,
			'columns'                   => array_keys( $ran_booster_counts ),
			'cleanup'                   => 'complete',
		)
	)
);
