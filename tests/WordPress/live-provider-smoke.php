<?php
/**
 * Live black-box provider smoke against real public upstream endpoints (#2458).
 *
 * Exercises Booster's installed runtime with zero HTTP mocking and zero credentials:
 * - Request 1 (`install`): live branch install + update via `PackageOperationService` / `ran-wp-branch-updater`,
 *   followed by live release list, inspection, and prospective install via `ProspectiveReleaseCandidateReader`
 *   and `NativeProspectiveReleaseFacade` / `ran-wp-release-updater`.
 * - Request 2 (`native-update`): fresh WordPress lifecycle proving live native release discovery
 *   (`wp_update_plugins()`) and real `Plugin_Upgrader::upgrade()` across cross-host HTTPS redirects,
 *   leaving the upgraded target intact for shutdown verification.
 * - Request 3 (`verify-cleanup`): fresh request asserting Request 2's shutdown verification recorded
 *   Activity `status = 'succeeded'` and `reason = 'release_updated'`, then tearing down the fixture.
 * - `cleanup`: idempotent teardown for the shell runner trap.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

use RAN\Activity\ActivityStore;
use RAN\AddOn\ReleaseTracking\NativeProspectiveReleaseFacade;
use RAN\AddOn\ReleaseTracking\ProspectiveReleaseResult;
use RAN\AdoptionIdentity;
use RAN\Deployment\DeploymentPolicy;
use RAN\Internal\ReleaseManagement\ProspectiveReleaseCandidateReader;
use RAN\PackageOperation;
use RAN\PackageOperationService;
use RAN\PackageRepositoryRequestResolver;
use RAN\PackageSource;
use RAN\RepositoryProvider\ProviderRequestFailed;
use RAN\Storage\PluginRepository;
use RAN\WordPress\ManagedReleaseTargetRegistrar;

$ran_booster_assert = static function ( bool $condition, string $message ): void {
	if ( ! $condition ) {
		// Diagnostic exception is consumed by the disposable CLI proof, not rendered as HTML.
		throw new RuntimeException( $message );
	}
};

$ran_booster_site = realpath( (string) getenv( 'RAN_BOOSTER_WORDPRESS_PATH' ) );
if ( ! ( defined( 'WP_CLI' ) && WP_CLI && current_user_can( 'manage_options' )
	&& '1' === getenv( 'RAN_BOOSTER_LIVE_PROVIDER_SMOKE_DISPOSABLE' )
	&& false !== $ran_booster_site && rtrim( ABSPATH, '/' ) === $ran_booster_site
	&& WP_CONTENT_DIR === $ran_booster_site . '/wp-content'
	&& WP_PLUGIN_DIR === $ran_booster_site . '/wp-content/plugins'
	&& get_theme_root() === $ran_booster_site . '/wp-content/themes'
	&& 'http://localhost' === get_option( 'siteurl' )
	&& is_file( $ran_booster_site . '/.ran-booster-disposable-test-site' )
	&& ! is_link( $ran_booster_site . '/.ran-booster-disposable-test-site' ) ) ) {
	throw new RuntimeException( 'Live provider smoke requires the exact marked disposable CI site.' );
}
// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Disposable fixture verifies its exact marker file directly.
$ran_booster_marker = file_get_contents( $ran_booster_site . '/.ran-booster-disposable-test-site' );
if ( ! is_string( $ran_booster_marker ) || 'RAN Booster disposable test site' !== trim( $ran_booster_marker ) ) {
	throw new RuntimeException( 'Live provider smoke requires the exact disposable-site marker.' );
}
foreach ( array( $ran_booster_site, WP_CONTENT_DIR, WP_PLUGIN_DIR, get_theme_root(), WP_PLUGIN_DIR . '/ran-booster' ) as $ran_booster_root ) {
	$ran_booster_assert( ! is_link( $ran_booster_root ) && realpath( $ran_booster_root ) === $ran_booster_root, 'Live provider smoke refuses symlinked roots.' );
}

$ran_booster_phase                   = (string) getenv( 'RAN_BOOSTER_LIVE_PHASE' );
$ran_booster_provider                = (string) getenv( 'RAN_BOOSTER_LIVE_PROVIDER' );
$ran_booster_repository              = (string) getenv( 'RAN_BOOSTER_LIVE_REPOSITORY' );
$ran_booster_branch                  = (string) getenv( 'RAN_BOOSTER_LIVE_BRANCH' );
$ran_booster_expected_plugin         = (string) getenv( 'RAN_BOOSTER_LIVE_EXPECTED_PLUGIN' );
$ran_booster_release_channel         = (string) getenv( 'RAN_BOOSTER_LIVE_RELEASE_CHANNEL' );
$ran_booster_expect_branch_redirect  = '0' !== (string) getenv( 'RAN_BOOSTER_LIVE_EXPECT_BRANCH_REDIRECT' );
$ran_booster_expect_release_redirect = '0' !== (string) getenv( 'RAN_BOOSTER_LIVE_EXPECT_RELEASE_REDIRECT' );

$ran_booster_assert(
	in_array( $ran_booster_phase, array( 'install', 'native-update', 'verify-cleanup', 'cleanup' ), true ),
	'Live provider smoke phase must be install, native-update, verify-cleanup, or cleanup.'
);
$ran_booster_assert(
	'' !== $ran_booster_provider && '' !== $ran_booster_repository && '' !== $ran_booster_branch
		&& 1 === preg_match( '#\A[a-z0-9][a-z0-9._-]*/[a-zA-Z0-9][a-zA-Z0-9._-]*\.php\z#D', $ran_booster_expected_plugin )
		&& 'ran-booster/ran-booster.php' !== $ran_booster_expected_plugin
		&& in_array( $ran_booster_release_channel, array( 'stable', 'prerelease' ), true ),
	'Live provider smoke fixture parameters are invalid.'
);

require_once ABSPATH . 'wp-admin/includes/file.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';
require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
require_once __DIR__ . '/disposable-management-cleanup.php';

$ran_booster_container = require __DIR__ . '/core-container-fixture.php';
// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolated fixture mirrors Core smoke scripts.
$plugins          = $ran_booster_container->make( PluginRepository::class );
$ran_booster_slug = explode( '/', $ran_booster_expected_plugin )[0];
$ran_booster_dir  = WP_PLUGIN_DIR . '/' . $ran_booster_slug;
$ran_booster_main = WP_PLUGIN_DIR . '/' . $ran_booster_expected_plugin;
$ran_booster_opt  = 'ran_booster_live_smoke_expected_version';

$ran_booster_cleanup_target = static function () use ( $plugins, $ran_booster_expected_plugin, $ran_booster_dir, $ran_booster_opt, $ran_booster_assert ): void {
	delete_option( $ran_booster_opt );
	$ran_booster_assert( ! is_link( $ran_booster_dir ), 'Live smoke cleanup refuses a symlinked plugin directory.' );
	if ( is_plugin_active( $ran_booster_expected_plugin ) ) {
		deactivate_plugins( $ran_booster_expected_plugin, true );
	}
	ran_booster_cleanup_fixture_management( $plugins, $ran_booster_expected_plugin );
	if ( is_dir( $ran_booster_dir ) ) {
		$removed = delete_plugins( array( $ran_booster_expected_plugin ) );
		$ran_booster_assert( ! is_wp_error( $removed ) && false !== $removed && ! file_exists( $ran_booster_dir ), 'Live smoke failed to delete the disposable fixture plugin.' );
	}
	wp_clean_plugins_cache( false );
};

if ( 'cleanup' === $ran_booster_phase ) {
	$ran_booster_cleanup_target();
	return;
}

// Strictly passive read-only telemetry on live HTTPS responses (zero request/response modification, zero URL paths or headers retained).
$ran_booster_http_trace = new class() {
	/** @var list<array{host: string, status: int}> */
	public array $events = array();

	public function record( mixed $response, string $url ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Record only the observed public host name for passive live-smoke telemetry.
		$host = parse_url( $url, PHP_URL_HOST );
		if ( ! is_string( $host ) || '' === $host || 'api.wordpress.org' === $host ) {
			return;
		}
		$status         = is_array( $response ) ? (int) wp_remote_retrieve_response_code( $response ) : 0;
		$this->events[] = array(
			'host'   => strtolower( $host ),
			'status' => $status,
		);
	}

	public function reset(): void {
		$this->events = array();
	}

	/** @return array{hosts: list<string>, redirect_hosts: list<string>, download_hosts: list<string>, count: int} */
	public function summary(): array {
		$hosts          = array();
		$redirect_hosts = array();
		$download_hosts = array();
		foreach ( $this->events as $event ) {
			$hosts[ $event['host'] ] = true;
			if ( in_array( $event['status'], array( 301, 302, 303, 307, 308 ), true ) ) {
				$redirect_hosts[ $event['host'] ] = true;
			} elseif ( 200 === $event['status'] ) {
				$download_hosts[ $event['host'] ] = true;
			}
		}

		return array(
			'hosts'          => array_keys( $hosts ),
			'redirect_hosts' => array_keys( $redirect_hosts ),
			'download_hosts' => array_keys( $download_hosts ),
			'count'          => count( $this->events ),
		);
	}
};
$ran_booster_debug_hook = static function ( mixed $response, string $context, string $class_name, array $parsed_args, string $url ) use ( $ran_booster_http_trace ): void {
	unset( $context, $class_name, $parsed_args );
	$ran_booster_http_trace->record( $response, $url );
};
add_action( 'http_api_debug', $ran_booster_debug_hook, PHP_INT_MAX, 5 );

$ran_booster_read_version = static function () use ( $ran_booster_main, $ran_booster_assert ): string {
	$ran_booster_assert( is_file( $ran_booster_main ) && ! is_link( $ran_booster_main ), 'Expected disposable fixture plugin file is missing.' );
	$headers = get_file_data( $ran_booster_main, array( 'Version' => 'Version' ), 'plugin' );
	$version = trim( (string) ( $headers['Version'] ?? '' ) );
	$ran_booster_assert( '' !== $version, 'Expected disposable fixture plugin Version header is empty.' );

	return $version;
};

$ran_booster_lower_version = static function () use ( $ran_booster_main, $ran_booster_assert ): void {
	$ran_booster_assert( is_file( $ran_booster_main ) && ! is_link( $ran_booster_main ), 'Cannot lower version of missing disposable fixture plugin.' );
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Disposable fixture edits only its own plugin header to exercise live updates.
	$source = file_get_contents( $ran_booster_main );
	if ( ! is_string( $source ) ) {
		throw new RuntimeException( 'Could not read disposable fixture plugin header.' );
	}
	$updated = preg_replace( '/^([ \t\*]*Version:[ \t]*)([^\r\n]+)/m', '${1}0.0.1', $source, 1, $replacements );
	if ( ! is_string( $updated ) || 1 !== $replacements ) {
		throw new RuntimeException( 'Could not rewrite Version header in disposable fixture plugin.' );
	}
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Disposable fixture updates only its own plugin header to test real update replacement.
	$written = file_put_contents( $ran_booster_main, $updated );
	$ran_booster_assert( strlen( $updated ) === $written, 'Could not persist lowered Version header for disposable fixture plugin.' );
	wp_clean_plugins_cache( false );
};

$ran_booster_assert_operation = static function ( array $outcome, string $label ) use ( $ran_booster_assert ): void {
	$ran_booster_assert(
		'succeeded' === ( $outcome['status'] ?? null ),
		'Live ' . $label . ' failed: ' . (string) wp_json_encode(
			array(
				'status'       => $outcome['status'] ?? null,
				'outcome_code' => $outcome['outcome_code'] ?? null,
			)
		)
	);
};

$ran_booster_assert_release_result = static function ( ProspectiveReleaseResult $result, string $expected_code, string $label ) use ( $ran_booster_assert ): void {
	if ( $result->successful() && $expected_code === $result->code() ) {
		return;
	}
	$data    = $result->data();
	$summary = array( 'code' => $result->code() );
	foreach ( array( 'provider_failure', 'rejection_reason', 'rejection_reasons', 'rate_limited_provider' ) as $key ) {
		if ( isset( $data[ $key ] ) ) {
			$summary[ $key ] = $data[ $key ];
		}
	}
	$ran_booster_assert( false, 'Live ' . $label . ' failed: ' . (string) wp_json_encode( $summary ) );
};

$ran_booster_assert_transfer = static function ( array $summary, string $stage, bool $expect_cross_host_redirect ) use ( $ran_booster_assert ): void {
	$ran_booster_assert(
		array() !== $summary['download_hosts'],
		'Live ' . $stage . ' did not record any live HTTPS 200 response: ' . (string) wp_json_encode( $summary )
	);
	if ( ! $expect_cross_host_redirect ) {
		return;
	}
	$ran_booster_assert( array() !== $summary['redirect_hosts'], 'Live ' . $stage . ' did not observe a real 3xx redirect.' );
	$off_origin_downloads = array_diff( $summary['download_hosts'], $summary['redirect_hosts'] );
	$ran_booster_assert(
		array() !== $off_origin_downloads,
		'Live ' . $stage . ' did not complete a 200 download on a separate storage host after redirect: ' . (string) wp_json_encode( $summary )
	);
};

try {
	if ( 'install' === $ran_booster_phase ) {
		$ran_booster_assert( ! file_exists( $ran_booster_dir ) && ! is_link( $ran_booster_dir ), 'Disposable fixture target already exists before live smoke.' );

		$ran_booster_resolver   = $ran_booster_container->make( PackageRepositoryRequestResolver::class );
		$ran_booster_operations = $ran_booster_container->make( PackageOperationService::class );
		$ran_booster_reader     = $ran_booster_container->make( ProspectiveReleaseCandidateReader::class );
		$ran_booster_facade     = $ran_booster_container->make( NativeProspectiveReleaseFacade::class );

		// Phase A: Live public branch install and update (for example api.github.com -> 302 -> codeload.github.com).
		$ran_booster_http_trace->reset();
		try {
			$ran_booster_resolved = $ran_booster_resolver->resolve_branch(
				array(
					'provider'          => $ran_booster_provider,
					'repository'        => $ran_booster_repository,
					'branch'            => $ran_booster_branch,
					'credential_id'     => '',
					'deployment_policy' => DeploymentPolicy::MANUAL->value,
				)
			);
		} catch ( ProviderRequestFailed $ran_booster_failure ) {
			throw new RuntimeException( 'Live branch resolution failed: ' . $ran_booster_failure->failure->reason, 0, $ran_booster_failure );
		}
		$ran_booster_install = $ran_booster_operations->execute(
			PackageOperation::for_package_install(
				'plugin',
				(string) $ran_booster_resolved['provider'],
				(string) $ran_booster_resolved['repository'],
				(string) $ran_booster_resolved['branch'],
				(string) $ran_booster_resolved['provider_repository_id'],
				'resolved',
				null,
				false,
				DeploymentPolicy::MANUAL,
				(string) $ran_booster_resolved['package_slug']
			)
		);
		$ran_booster_assert_operation( $ran_booster_install, 'branch install' );
		$ran_booster_assert( ! is_plugin_active( $ran_booster_expected_plugin ), 'Live branch install must leave new plugin inactive.' );
		$ran_booster_branch_pkg     = $plugins->booster_plugin_from_file( $ran_booster_expected_plugin );
		$ran_booster_branch_version = $ran_booster_read_version();
		$ran_booster_assert(
			PackageSource::BRANCH === $ran_booster_branch_pkg->get_source()
				&& '0.0.1' !== $ran_booster_branch_version,
			'Live branch install did not adopt a valid branch package.'
		);
		$ran_booster_branch_install_trace = $ran_booster_http_trace->summary();
		$ran_booster_assert_transfer( $ran_booster_branch_install_trace, 'branch install', $ran_booster_expect_branch_redirect );

		// Lower installed version to 0.0.1 and execute a live branch update back to upstream branch HEAD.
		$ran_booster_lower_version();
		$ran_booster_assert( '0.0.1' === $ran_booster_read_version(), 'Failed to seed lowered branch version.' );
		$ran_booster_http_trace->reset();
		$ran_booster_branch_update = $ran_booster_operations->execute(
			PackageOperation::from_input(
				'update-plugin',
				array(
					'file'                            => $ran_booster_expected_plugin,
					'repository'                      => (string) $ran_booster_branch_pkg->get_repository(),
					'expected_provider'               => (string) $ran_booster_branch_pkg->get_provider_code(),
					'expected_provider_repository_id' => (string) $ran_booster_branch_pkg->get_provider_repository_id(),
					'expected_repository'             => (string) $ran_booster_branch_pkg->get_repository(),
					'expected_branch'                 => (string) $ran_booster_branch_pkg->get_branch(),
					'expected_credential_id'          => $ran_booster_branch_pkg->get_credential_id(),
					'expected_subdirectory'           => (string) $ran_booster_branch_pkg->get_subdirectory(),
					'expected_private'                => '0',
					'expected_package_slug'           => (string) $ran_booster_branch_pkg->get_slug(),
					'expected_deployment_policy'      => $ran_booster_branch_pkg->get_deployment_policy()->value,
					'expected_source'                 => $ran_booster_branch_pkg->get_source()->value,
					'expected_source_revision'        => (string) $ran_booster_branch_pkg->get_source_revision(),
					'expected_adoption_token'         => (string) AdoptionIdentity::of( $ran_booster_branch_pkg ),
				)
			)
		);
		$ran_booster_assert_operation( $ran_booster_branch_update, 'branch update' );
		$ran_booster_assert(
			$ran_booster_branch_version === $ran_booster_read_version() && ! is_plugin_active( $ran_booster_expected_plugin ),
			'Live branch update did not restore the upstream branch version while staying inactive.'
		);
		$ran_booster_branch_update_trace = $ran_booster_http_trace->summary();
		$ran_booster_assert_transfer( $ran_booster_branch_update_trace, 'branch update', $ran_booster_expect_branch_redirect );

		// Remove the branch-managed fixture cleanly before exercising the live release lifecycle.
		$ran_booster_branch_after = $plugins->booster_plugin_from_file( $ran_booster_expected_plugin );
		$ran_booster_removed      = $ran_booster_operations->execute(
			PackageOperation::from_input(
				'unlink-delete-plugin',
				array(
					'file'                     => $ran_booster_expected_plugin,
					'confirm_package_removal'  => '1',
					'expected_source_revision' => (string) $ran_booster_branch_after->get_source_revision(),
					'expected_adoption_token'  => (string) AdoptionIdentity::of( $ran_booster_branch_after ),
				)
			)
		);
		$ran_booster_assert(
			'deleted' === ( $ran_booster_removed['status'] ?? null ) && ! file_exists( $ran_booster_dir ),
			'Live branch teardown failed before release phase.'
		);

		// Phase B: Live public release discovery, inspection, and prospective install (api.github.com -> 302 -> storage host).
		$ran_booster_release_request = array(
			'provider'      => $ran_booster_provider,
			'repository'    => $ran_booster_repository,
			'credential_id' => '',
			'branch'        => $ran_booster_branch,
		);
		$ran_booster_http_trace->reset();
		$ran_booster_candidates = $ran_booster_reader->read( 'plugin', $ran_booster_release_request, $ran_booster_release_channel );
		$ran_booster_assert_release_result( $ran_booster_candidates, 'release_candidates_available', 'release listing' );
		$ran_booster_top = $ran_booster_candidates->data()['candidates'][0] ?? null;
		$ran_booster_assert(
			is_array( $ran_booster_top )
				&& is_string( $ran_booster_top['release_id'] ?? null ) && '' !== $ran_booster_top['release_id']
				&& is_string( $ran_booster_top['tag'] ?? null ) && '' !== $ran_booster_top['tag']
				&& is_string( $ran_booster_top['version'] ?? null ) && '' !== $ran_booster_top['version'],
			'Live release listing returned no eligible candidate.'
		);
		$ran_booster_release_id      = (string) $ran_booster_top['release_id'];
		$ran_booster_release_tag     = (string) $ran_booster_top['tag'];
		$ran_booster_release_version = (string) $ran_booster_top['version'];

		$ran_booster_http_trace->reset();
		$ran_booster_inspection = $ran_booster_facade->inspect(
			'plugin',
			$ran_booster_release_request,
			$ran_booster_release_id,
			$ran_booster_release_tag,
			$ran_booster_release_channel
		);
		$ran_booster_assert_release_result( $ran_booster_inspection, 'release_ready', 'release inspection' );
		$ran_booster_fingerprint = (string) ( $ran_booster_inspection->data()['fingerprint'] ?? '' );
		$ran_booster_assert( 1 === preg_match( '/\Av2:[a-f0-9]{64}\z/D', $ran_booster_fingerprint ), 'Live release inspection returned an invalid fingerprint.' );
		$ran_booster_release_inspect_trace = $ran_booster_http_trace->summary();
		$ran_booster_assert_transfer( $ran_booster_release_inspect_trace, 'release inspection', $ran_booster_expect_release_redirect );

		$ran_booster_http_trace->reset();
		$ran_booster_prospective = $ran_booster_facade->install(
			'plugin',
			$ran_booster_release_request,
			$ran_booster_release_id,
			$ran_booster_release_tag,
			$ran_booster_fingerprint,
			$ran_booster_release_channel
		);
		$ran_booster_assert_release_result( $ran_booster_prospective, 'installed', 'prospective release install' );
		$ran_booster_assert( ! is_plugin_active( $ran_booster_expected_plugin ), 'Live prospective release install must leave new plugin inactive.' );
		$ran_booster_release_pkg = $plugins->booster_plugin_from_file( $ran_booster_expected_plugin );
		$ran_booster_assert(
			PackageSource::RELEASE_ASSET === $ran_booster_release_pkg->get_source()
				&& $ran_booster_release_version === $ran_booster_read_version(),
			'Live prospective release install did not adopt the expected release version.'
		);
		$ran_booster_release_install_trace = $ran_booster_http_trace->summary();
		$ran_booster_assert_transfer( $ran_booster_release_install_trace, 'release install', $ran_booster_expect_release_redirect );

		// Seed version 0.0.1 on disk so Request 2 exercises real native WordPress release discovery and upgrade.
		update_option( $ran_booster_opt, $ran_booster_release_version, false );
		$ran_booster_lower_version();
		$ran_booster_assert( '0.0.1' === $ran_booster_read_version(), 'Failed to seed lowered release version for native update phase.' );

		WP_CLI::success( // @phpstan-ignore class.notFound (External WP-CLI contract supplied by eval-file.)
			(string) wp_json_encode(
				array(
					'phase'          => 'install',
					'provider'       => $ran_booster_provider,
					'repository'     => $ran_booster_repository,
					'branch_version' => $ran_booster_branch_version,
					'release_tag'    => $ran_booster_release_tag,
					'release_ver'    => $ran_booster_release_version,
					'traces'         => array(
						'branch_install'  => $ran_booster_branch_install_trace,
						'branch_update'   => $ran_booster_branch_update_trace,
						'release_inspect' => $ran_booster_release_inspect_trace,
						'release_install' => $ran_booster_release_install_trace,
					),
				)
			)
		);
		return;
	}

	if ( 'native-update' === $ran_booster_phase ) {
		// Request 2 (`native-update`): verify fresh after_setup_theme registration, live native discovery, and real Plugin_Upgrader upgrade.
		// Leave the upgraded plugin intact on disk so the updater's real shutdown verification confirms the outcome before Request 3 cleans up.
		$ran_booster_expected_version = (string) get_option( $ran_booster_opt, '' );
		$ran_booster_assert( '' !== $ran_booster_expected_version && '0.0.1' === $ran_booster_read_version(), 'Native update phase requires the seeded 0.0.1 release fixture from Request 1.' );
		$ran_booster_assert( 1 <= did_action( 'after_setup_theme' ), 'Native update phase did not cross after_setup_theme.' );

		$ran_booster_registrar = $ran_booster_container->make( ManagedReleaseTargetRegistrar::class );
		$ran_booster_target    = $ran_booster_registrar->target( 'plugin', $ran_booster_expected_plugin );
		$ran_booster_assert( null !== $ran_booster_target && $ran_booster_target->status()->active, 'Live managed release target did not register as active in Request 2.' );

		$ran_booster_http_trace->reset();
		delete_site_transient( 'update_plugins' );
		wp_update_plugins();
		$ran_booster_updates = get_site_transient( 'update_plugins' );
		$ran_booster_offer   = is_object( $ran_booster_updates ) && isset( $ran_booster_updates->response[ $ran_booster_expected_plugin ] )
			? $ran_booster_updates->response[ $ran_booster_expected_plugin ]
			: null;
		if ( is_array( $ran_booster_offer ) ) {
			$ran_booster_offer = (object) $ran_booster_offer;
		}
		$ran_booster_assert(
			is_object( $ran_booster_offer ) && is_string( $ran_booster_offer->new_version ?? null ) && hash_equals( $ran_booster_expected_version, $ran_booster_offer->new_version ),
			'Live native WordPress update check did not offer expected release ' . $ran_booster_expected_version
		);
		$ran_booster_discovery_trace = $ran_booster_http_trace->summary();

		$ran_booster_http_trace->reset();
		// Use WP_Upgrader_Skin (not Automatic_Upgrader_Skin) so ManagedReleaseTargetRegistrar authorizes a manual native upgrade outside wp_maybe_auto_update.
		$ran_booster_skin     = new WP_Upgrader_Skin();
		$ran_booster_upgraded = ( new Plugin_Upgrader( $ran_booster_skin ) )->upgrade( $ran_booster_expected_plugin, array( 'clear_update_cache' => false ) );
		if ( true !== $ran_booster_upgraded ) {
			$ran_booster_skin_result = $ran_booster_skin->result;
			$ran_booster_assert(
				false,
				'Live native Plugin_Upgrader release upgrade failed: ' . (string) wp_json_encode(
					array(
						'return'      => is_wp_error( $ran_booster_upgraded ) ? $ran_booster_upgraded->get_error_code() : gettype( $ran_booster_upgraded ),
						'skin_result' => is_wp_error( $ran_booster_skin_result ) ? $ran_booster_skin_result->get_error_code() : gettype( $ran_booster_skin_result ),
					)
				)
			);
		}
		wp_clean_plugins_cache( false );
		$ran_booster_upgraded_pkg = $plugins->booster_plugin_from_file( $ran_booster_expected_plugin );
		$ran_booster_assert(
			$ran_booster_expected_version === $ran_booster_read_version()
				&& PackageSource::RELEASE_ASSET === $ran_booster_upgraded_pkg->get_source()
				&& ! is_plugin_active( $ran_booster_expected_plugin ),
			'Live native release update did not upgrade the plugin cleanly to ' . $ran_booster_expected_version
		);
		$ran_booster_upgrade_trace = $ran_booster_http_trace->summary();
		$ran_booster_assert_transfer( $ran_booster_upgrade_trace, 'native release update', $ran_booster_expect_release_redirect );

		WP_CLI::success( // @phpstan-ignore class.notFound (External WP-CLI contract supplied by eval-file.)
			(string) wp_json_encode(
				array(
					'phase'            => 'native-update',
					'provider'         => $ran_booster_provider,
					'repository'       => $ran_booster_repository,
					'upgraded_version' => $ran_booster_expected_version,
					'cleanup'          => 'deferred',
					'traces'           => array(
						'native_discovery' => $ran_booster_discovery_trace,
						'native_upgrade'   => $ran_booster_upgrade_trace,
					),
				)
			)
		);
		return;
	}

	// Request 3 (`verify-cleanup`): verify Request 2's real shutdown verification recorded release_updated in Activity before cleaning up.
	$ran_booster_expected_version = (string) get_option( $ran_booster_opt, '' );
	$ran_booster_assert( '' !== $ran_booster_expected_version, 'Verify-cleanup phase requires the expected version recorded by Request 1.' );
	$ran_booster_verified_pkg = $plugins->booster_plugin_from_file( $ran_booster_expected_plugin );
	$ran_booster_assert(
		$ran_booster_expected_version === $ran_booster_read_version()
			&& PackageSource::RELEASE_ASSET === $ran_booster_verified_pkg->get_source()
			&& ! is_plugin_active( $ran_booster_expected_plugin ),
		'Upgraded fixture state changed after Request 2 shutdown.'
	);

	$ran_booster_activity = $ran_booster_container->make( ActivityStore::class );
	$ran_booster_assert( $ran_booster_activity->available(), 'Activity storage is unavailable during verify-cleanup.' );
	$ran_booster_history = $ran_booster_activity->activity_history(
		array(
			'operation'        => 'package.update',
			'subject_type'     => 'plugin',
			'subject_identity' => $ran_booster_expected_plugin,
			'provider'         => $ran_booster_provider,
		),
		null,
		5
	);
	$ran_booster_latest  = $ran_booster_history['available'] ? ( $ran_booster_history['records'][0] ?? null ) : null;
	$ran_booster_status  = is_array( $ran_booster_latest ) && is_string( $ran_booster_latest['status'] ?? null ) ? $ran_booster_latest['status'] : '';
	$ran_booster_reason  = is_array( $ran_booster_latest ) && is_string( $ran_booster_latest['reason'] ?? null ) ? $ran_booster_latest['reason'] : '';
	$ran_booster_assert(
		'succeeded' === $ran_booster_status && 'release_updated' === $ran_booster_reason,
		'Native release update shutdown did not confirm release_updated in Activity: ' . (string) wp_json_encode(
			array(
				'available' => $ran_booster_history['available'],
				'status'    => $ran_booster_status,
				'reason'    => $ran_booster_reason,
			)
		)
	);

	$ran_booster_cleanup_target();

	WP_CLI::success( // @phpstan-ignore class.notFound (External WP-CLI contract supplied by eval-file.)
		(string) wp_json_encode(
			array(
				'phase'            => 'verify-cleanup',
				'provider'         => $ran_booster_provider,
				'repository'       => $ran_booster_repository,
				'upgraded_version' => $ran_booster_expected_version,
				'activity_status'  => $ran_booster_status,
				'activity_reason'  => $ran_booster_reason,
				'cleanup'          => 'complete',
			)
		)
	);
} finally {
	remove_action( 'http_api_debug', $ran_booster_debug_hook, PHP_INT_MAX );
}
