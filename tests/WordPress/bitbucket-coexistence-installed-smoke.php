<?php
/**
 * Installed-WordPress proof for immutable Bitbucket Cloud coexistence and release install/update (#1925).
 *
 * Executed across isolated WP-CLI requests by `bitbucket-coexistence-installed-smoke.sh`:
 * - `lookup`: verifies immutable Bitbucket `0.1.0-beta.24` registers under `bb`, satisfies Layer 1
 *   catalog parity without beta allowlist entries, and executes bounded public lookup while GitHub
 *   is bundled, superseded, or unavailable after a failed claim.
 * - `install`: builds deterministic fixture release ZIPs (`1.0.0` and `1.1.0`) and exercises Core's
 *   `ProspectiveReleaseCandidateReader` + `NativeProspectiveReleaseFacade` through the real active
 *   Bitbucket provider across its `api.bitbucket.org` -> `bbuseruploads.s3.amazonaws.com` `302`
 *   redirect to install and adopt `ran-booster-bb-smoke-pkg` v`1.0.0` inactive.
 * - `update`: boots a fresh PHP process, confirms `ManagedReleaseTargetRegistrar` activates the
 *   adopted Bitbucket target, discovers `v1.1.0` via `wp_update_plugins()`, and upgrades in place
 *   through WordPress's native `Plugin_Upgrader`.
 * - `cleanup`: idempotently unmanages and deletes `ran-booster-bb-smoke-pkg`.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

use RAN\AddOn\ReleaseTracking\NativeProspectiveReleaseFacade;
use RAN\Booster;
use RAN\Internal\CoreContainer;
use RAN\Internal\ReleaseManagement\ProspectiveReleaseCandidateReader;
use RAN\PackageSource;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\RepositoryLookupRequest;
use RAN\RepositoryProvider\RepositoryReleaseNativeTarget;
use RAN\RepositoryProvider\RepositoryReleaseSupport;
use RAN\Storage\PluginRepository;
use RAN\Tooling\ListedExtensionVerifier;
use RAN\WordPress\ManagedReleaseTargetRegistrar;

require_once dirname( __DIR__, 2 ) . '/scripts/verify-listed-extensions.php';
require_once __DIR__ . '/disposable-management-cleanup.php';

( static function (): void {
	$assert = static function ( bool $condition, string $message ): void {
		if ( ! $condition ) {
			// Diagnostic exception is consumed by the disposable CLI proof, not rendered as HTML.
			throw new RuntimeException( $message );
		}
	};

	$site         = realpath( (string) getenv( 'RAN_BOOSTER_WORDPRESS_PATH' ) );
	$expected_gh  = getenv( 'RAN_BOOSTER_BITBUCKET_EXPECT_GH' );
	$phase        = getenv( 'RAN_BOOSTER_BITBUCKET_PHASE' );
	$phase        = is_string( $phase ) && '' !== $phase ? $phase : 'lookup';
	$archive_root = realpath( (string) getenv( 'RAN_BOOSTER_BITBUCKET_ARCHIVE_ROOT' ) );
	if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! current_user_can( 'manage_options' )
		|| '1' !== getenv( 'RAN_BOOSTER_BITBUCKET_TEST_DISPOSABLE' )
		|| ! in_array( $expected_gh, array( ProviderRegistry::GITHUB_BUNDLED, 'ran-booster-github-provider-extension', ProviderRegistry::GITHUB_SUPERSEDE_FAILED ), true )
		|| ! in_array( $phase, array( 'lookup', 'install', 'update', 'cleanup' ), true )
		|| false === $site || rtrim( ABSPATH, '/' ) !== $site
		|| WP_CONTENT_DIR !== $site . '/wp-content'
		|| WP_PLUGIN_DIR !== $site . '/wp-content/plugins'
		|| 'http://localhost' !== get_option( 'siteurl' )
		|| ( 'lookup' !== $phase && false === $archive_root ) ) {
		throw new RuntimeException( 'Bitbucket coexistence proof requires the marked disposable CI site and valid phase.' );
	}

	$marker = $site . '/.ran-booster-disposable-test-site';
	$assert( is_file( $marker ) && ! is_link( $marker ), 'Disposable marker is unavailable.' );
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read the exact disposable fixture marker without a filesystem abstraction.
	$marker_bytes = file_get_contents( $marker );
	$assert( is_string( $marker_bytes ) && 'RAN Booster disposable test site' === trim( $marker_bytes ), 'Disposable marker does not match.' );

	$bb_root = WP_PLUGIN_DIR . '/ran-booster-bitbucket';
	foreach ( array( $site, WP_CONTENT_DIR, WP_PLUGIN_DIR, $bb_root ) as $path ) {
		$assert( ! is_link( $path ) && realpath( $path ) === $path, 'Bitbucket proof refuses shared or noncanonical roots.' );
	}
	require_once ABSPATH . 'wp-admin/includes/file.php';
	require_once ABSPATH . 'wp-admin/includes/plugin.php';
	require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';

	$bb_headers = get_plugin_data( $bb_root . '/ran-booster-bitbucket.php', false, false );
	$assert(
		'0.1.0-beta.24' === ( $bb_headers['Version'] ?? '' )
		&& is_plugin_active( 'ran-booster-bitbucket/ran-booster-bitbucket.php' )
		&& is_plugin_active( 'ran-booster/ran-booster.php' ),
		'The exact released Bitbucket 0.1.0-beta.24 and Core must be active.'
	);

	$pkg_slug       = 'ran-booster-bb-smoke-pkg';
	$pkg_identifier = $pkg_slug . '/' . $pkg_slug . '.php';
	$pkg_dir        = WP_PLUGIN_DIR . '/' . $pkg_slug;
	$pkg_repo       = 'rocketsarenostalgic/' . $pkg_slug;
	$pkg_uuid       = '{b5a14489-3bbb-4914-9568-01ee989751e2}';
	$owned_marker   = is_string( $archive_root ) ? $archive_root . '/owned-bb-smoke-pkg' : '';

	$container = require __DIR__ . '/core-container-fixture.php';
	if ( ! $container instanceof CoreContainer ) {
		throw new RuntimeException( 'Core container fixture did not return CoreContainer.' );
	}
	$plugins = $container->make( PluginRepository::class );
	if ( ! $plugins instanceof PluginRepository ) {
		throw new RuntimeException( 'Core container did not return PluginRepository.' );
	}

	if ( 'cleanup' === $phase ) {
		if ( '' === $owned_marker || ! is_file( $owned_marker ) || is_link( $owned_marker ) ) {
			echo 'Bitbucket smoke fixture ownership marker absent; skipping cleanup.' . PHP_EOL;
			return;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read the disposable run-owned marker directly without a filesystem abstraction.
		$owned_receipt = file_get_contents( $owned_marker );
		$assert(
			is_string( $owned_receipt ) && hash_equals( $pkg_identifier, trim( $owned_receipt ) ),
			'Bitbucket smoke fixture ownership marker does not match.'
		);
		ran_booster_cleanup_fixture_management( $plugins, $pkg_identifier );
		if ( is_plugin_active( $pkg_identifier ) ) {
			deactivate_plugins( $pkg_identifier, true );
		}
		if ( is_dir( $pkg_dir ) && ! is_link( $pkg_dir ) ) {
			$deleted = delete_plugins( array( $pkg_identifier ) );
			$assert( true === $deleted, 'Unable to delete Bitbucket smoke fixture plugin.' );
		}
		delete_site_transient( 'update_plugins' );
		wp_delete_file( $owned_marker );
		echo 'Bitbucket smoke fixture cleanup passed.' . PHP_EOL;
		return;
	}

	$assert_no_credential_headers = static function ( array $arguments, string $context ): void {
		$headers = $arguments['headers'] ?? null;
		if ( ! is_array( $headers ) ) {
			throw new RuntimeException( 'Unexpected HTTP header representation during ' . $context . '.' );
		}
		foreach ( array_keys( $headers ) as $header ) {
			if ( ! is_string( $header ) || in_array( strtolower( $header ), array( 'authorization', 'proxy-authorization', 'cookie' ), true ) ) {
				throw new RuntimeException( 'Credential-bearing HTTP header during ' . $context . '.' );
			}
		}
	};

	if ( 'lookup' === $phase ) {
		$requests  = (object) array( 'count' => 0 );
		$transport = static function ( mixed $response, array $arguments, string $url ) use ( &$requests, $assert_no_credential_headers ): array {
			unset( $response );
			$assert_no_credential_headers( $arguments, 'public Bitbucket lookup' );
			if ( 'https://api.bitbucket.org/2.0/repositories/rocketsarenostalgic/ran-booster-fixture-public-plugin?fields=uuid%2Cfull_name%2Cis_private%2Cmainbranch.name' !== $url
				|| 0 !== ( $arguments['redirection'] ?? null )
				|| 262145 !== ( $arguments['limit_response_size'] ?? null )
				|| true !== ( $arguments['reject_unsafe_urls'] ?? null )
				|| 'application/json' !== ( $arguments['headers']['Accept'] ?? null )
				|| 'RAN-Booster' !== ( $arguments['headers']['User-Agent'] ?? null ) ) {
				throw new RuntimeException( 'Unexpected or credential-bearing HTTP request during Bitbucket coexistence proof.' );
			}
			++$requests->count;
			return array(
				'headers'  => array(),
				'body'     => wp_json_encode(
					array(
						'uuid'       => '{5a314489-3bbb-4914-9568-01ee989751e1}',
						'full_name'  => 'rocketsarenostalgic/ran-booster-fixture-public-plugin',
						'is_private' => false,
						'mainbranch' => array( 'name' => 'main' ),
					)
				),
				'response' => array(
					'code'    => 200,
					'message' => 'OK',
				),
				'cookies'  => array(),
				'filename' => null,
			);
		};
		add_filter( 'pre_http_request', $transport, PHP_INT_MIN, 3 );
		try {
			$registry = $container->make( ProviderRegistry::class );
			if ( ! $registry instanceof ProviderRegistry ) {
				throw new RuntimeException( 'Core container did not return ProviderRegistry.' );
			}
			$github_ok = $expected_gh === $registry->github_supplier()
				&& ( ProviderRegistry::GITHUB_SUPERSEDE_FAILED !== $expected_gh ) === isset( $registry->all()['gh'] );
			$assert( $registry->is_sealed() && $github_ok, 'Installed GitHub supplier does not match the explicit proof phase.' );

			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read the installed Core bootstrap file directly for Layer 1 parity.
			$core_bootstrap = file_get_contents( WP_PLUGIN_DIR . '/ran-booster/ran-booster.php' );
			if ( ! is_string( $core_bootstrap ) ) {
				throw new RuntimeException( 'Could not read installed Core bootstrap for Bitbucket coexistence check.' );
			}
			$core_headers = ListedExtensionVerifier::parse_plugin_headers( $core_bootstrap );
			$evaluation   = ListedExtensionVerifier::evaluate_layer_one(
				$core_headers['Version'][0] ?? '',
				ListedExtensionVerifier::extract_core_api_constants( $core_bootstrap ),
				Booster::extension_declarations( false ),
				ListedExtensionVerifier::load_allowlist( dirname( __DIR__, 2 ) . '/scripts/listed-extension-compat-allowlist.json' )
			);
			$assert( array() === $evaluation['errors'], 'Listed extension Layer 1 compatibility check failed during Bitbucket coexistence proof.' );
			$assert( ! isset( $evaluation['allowlisted_ids']['ran-booster-bitbucket'] ), 'Bitbucket 0.1.0-beta.24 must not rely on a beta compatibility allowlist.' );

			$provider   = $registry->get( 'bb' );
			$reflection = new ReflectionClass( $provider );
			$file       = $reflection->getFileName();
			$assert(
				str_starts_with( $reflection->getName(), 'RAN\\Booster\\Bitbucket\\' )
				&& false !== $file && str_starts_with( $file, $bb_root . '/' )
				&& 'bb' === $provider->get_metadata()->code->value
				&& $provider instanceof RepositoryReleaseSupport,
				'Core did not provide the actual installed Bitbucket API 17 release-capable implementation.'
			);
			$assert( 0 === $requests->count, 'Provider composition performed unexpected HTTP.' );

			$repository = $provider->resolve_repository(
				new RepositoryLookupRequest( 'rocketsarenostalgic/ran-booster-fixture-public-plugin', null, true )
			);
			$assert(
				1 === $requests->count
				&& 'rocketsarenostalgic/ran-booster-fixture-public-plugin' === $repository->locator
				&& '{5a314489-3bbb-4914-9568-01ee989751e1}' === $repository->provider_repository_id
				&& ! $repository->private
				&& 'main' === $repository->default_branch,
				'Bitbucket public lookup assertion failed.'
			);
		} finally {
			remove_filter( 'pre_http_request', $transport, PHP_INT_MIN );
		}
		echo 'Actual installed Bitbucket public lookup passed with the expected GitHub supplier.' . PHP_EOL;
		return;
	}

	// Build or locate deterministic fixture release archives for the Bitbucket install/update phases.
	$assert( is_string( $archive_root ) && ! is_link( $archive_root ) && realpath( $archive_root ) === $archive_root, 'Bitbucket archive root is invalid.' );
	$zip_v1    = $archive_root . '/' . $pkg_slug . '-1.0.0.zip';
	$zip_v2    = $archive_root . '/' . $pkg_slug . '-1.1.0.zip';
	$write_zip = static function ( string $path, string $version ) use ( $pkg_slug, $pkg_repo, $assert ): void {
		$zip    = new ZipArchive();
		$opened = $zip->open( $path, ZipArchive::CREATE | ZipArchive::OVERWRITE );
		$assert( true === $opened, 'Unable to create Bitbucket smoke fixture ZIP: ' . $version );
		$contents = "<?php\n/**\n * Plugin Name: RAN Booster Bitbucket Smoke Package\n * Version: {$version}\n * Requires at least: 7.0\n * Requires PHP: 8.3\n * Update URI: https://bitbucket.org/{$pkg_repo}\n */\n";
		$zip->addFromString( $pkg_slug . '/' . $pkg_slug . '.php', $contents );
		$zip->close();
	};
	if ( 'install' === $phase ) {
		$assert(
			! file_exists( $pkg_dir ) && ! is_link( $pkg_dir ) && ! $plugins->has_management_record( $pkg_identifier ),
			'Bitbucket smoke fixture plugin or management record already exists.'
		);
		$write_zip( $zip_v1, '1.0.0' );
		$write_zip( $zip_v2, '1.1.0' );
	}
	$size_v1 = filesize( $zip_v1 );
	$size_v2 = filesize( $zip_v2 );
	$assert( is_int( $size_v1 ) && $size_v1 > 0 && is_int( $size_v2 ) && $size_v2 > 0, 'Bitbucket smoke fixture ZIP sizes are invalid.' );

	$expose_v2 = 'update' === $phase;
	$counts    = (object) array(
		'hop1' => 0,
		'hop2' => 0,
	);
	$http      = static function ( mixed $preempt, mixed $arguments, mixed $url ) use ( $pkg_slug, $pkg_repo, $pkg_uuid, $zip_v1, $zip_v2, $size_v1, $size_v2, $expose_v2, &$counts, $assert_no_credential_headers ): mixed {
		if ( ! is_string( $url ) || ! is_array( $arguments ) ) {
			return $preempt;
		}
		if ( str_starts_with( $url, 'https://api.wordpress.org/plugins/update-check/' ) ) {
			return array(
				'headers'  => array(),
				'body'     => (string) wp_json_encode(
					array(
						'plugins'      => array(),
						'translations' => array(),
						'no_update'    => array(),
					)
				),
				'response' => array(
					'code'    => 200,
					'message' => 'OK',
				),
				'cookies'  => array(),
				'filename' => null,
			);
		}
		$parsed = wp_parse_url( $url );
		$host   = is_array( $parsed ) && is_string( $parsed['host'] ?? null ) ? strtolower( $parsed['host'] ) : '';
		$path   = is_array( $parsed ) && is_string( $parsed['path'] ?? null ) ? $parsed['path'] : '';
		$base   = '/2.0/repositories/' . $pkg_repo;

		if ( 'bbuseruploads.s3.amazonaws.com' === $host ) {
			$assert_no_credential_headers( $arguments, 'Bitbucket S3 redirect download' );
			if ( true !== ( $arguments['stream'] ?? false ) || ! is_string( $arguments['filename'] ?? null ) ) {
				return new WP_Error( 'bb_smoke_s3_not_streaming', 'Expected streaming Bitbucket S3 download.' );
			}
			$source = match ( $path ) {
				'/' . $pkg_slug . '-1.0.0.zip' => $zip_v1,
				'/' . $pkg_slug . '-1.1.0.zip' => $zip_v2,
				default                        => '',
			};
			if ( '' === $source || ! copy( $source, $arguments['filename'] ) ) {
				return new WP_Error( 'bb_smoke_s3_copy_failed', 'Unable to stream Bitbucket smoke fixture ZIP.' );
			}
			++$counts->hop2;
			return array(
				'headers'  => array(),
				'body'     => '',
				'response' => array(
					'code'    => 200,
					'message' => 'OK',
				),
				'cookies'  => array(),
				'filename' => $arguments['filename'],
			);
		}

		if ( 'api.bitbucket.org' !== $host ) {
			return new WP_Error( 'bb_smoke_host_blocked', 'Unexpected outbound host during Bitbucket smoke: ' . $host );
		}
		$assert_no_credential_headers( $arguments, 'Bitbucket smoke API' );

		if ( true === ( $arguments['stream'] ?? false ) ) {
			if ( 0 !== ( $arguments['redirection'] ?? null ) || ! is_string( $arguments['filename'] ?? null ) ) {
				return new WP_Error( 'bb_smoke_hop1_invalid', 'Bitbucket Hop 1 download must disable redirects and stream.' );
			}
			$asset = match ( $path ) {
				$base . '/downloads/' . $pkg_slug . '-1.0.0.zip' => $pkg_slug . '-1.0.0.zip',
				$base . '/downloads/' . $pkg_slug . '-1.1.0.zip' => $pkg_slug . '-1.1.0.zip',
				default                                          => '',
			};
			if ( '' === $asset ) {
				return new WP_Error( 'bb_smoke_asset_unknown', 'Unexpected Bitbucket download asset path.' );
			}
			++$counts->hop1;
			return array(
				'headers'  => array(
					'location' => 'https://bbuseruploads.s3.amazonaws.com/' . $asset . '?Signature=fixture',
				),
				'body'     => '',
				'response' => array(
					'code'    => 302,
					'message' => 'Found',
				),
				'cookies'  => array(),
				'filename' => $arguments['filename'],
			);
		}

		$downloads = array(
			array(
				'name'       => $pkg_slug . '-1.0.0.zip',
				'size'       => $size_v1,
				'created_on' => '2026-12-29T12:00:00.000000+00:00',
			),
		);
		$tags      = array( array( 'name' => 'v1.0.0' ) );
		if ( $expose_v2 ) {
			array_unshift(
				$downloads,
				array(
					'name'       => $pkg_slug . '-1.1.0.zip',
					'size'       => $size_v2,
					'created_on' => '2026-12-30T00:00:00.000000+00:00',
				)
			);
			array_unshift( $tags, array( 'name' => 'v1.1.0' ) );
		}

		if ( $path === $base ) {
			$body = array(
				'uuid'       => $pkg_uuid,
				'full_name'  => $pkg_repo,
				'is_private' => false,
				'mainbranch' => array( 'name' => 'main' ),
			);
		} elseif ( $path === $base . '/downloads' ) {
			$body = array(
				'values' => $downloads,
				'next'   => null,
			);
		} elseif ( $path === $base . '/refs/tags' ) {
			$body = array(
				'values' => $tags,
				'next'   => null,
			);
		} elseif ( $path === $base . '/refs/tags/v1.0.0' ) {
			$body = array(
				'name'   => 'v1.0.0',
				'target' => array(
					'hash'       => str_repeat( 'a', 40 ),
					'repository' => array(
						'uuid'      => $pkg_uuid,
						'full_name' => $pkg_repo,
					),
				),
			);
		} elseif ( $expose_v2 && $path === $base . '/refs/tags/v1.1.0' ) {
			$body = array(
				'name'   => 'v1.1.0',
				'target' => array(
					'hash'       => str_repeat( 'b', 40 ),
					'repository' => array(
						'uuid'      => $pkg_uuid,
						'full_name' => $pkg_repo,
					),
				),
			);
		} else {
			return new WP_Error( 'bb_smoke_route_denied', 'Unexpected Bitbucket API path: ' . $path );
		}

		return array(
			'headers'  => array(),
			'body'     => (string) wp_json_encode( $body ),
			'response' => array(
				'code'    => 200,
				'message' => 'OK',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	};

	add_filter( 'pre_http_request', $http, PHP_INT_MIN, 3 );
	try {
		if ( 'install' === $phase ) {
			$reader = $container->make( ProspectiveReleaseCandidateReader::class );
			$facade = $container->make( NativeProspectiveReleaseFacade::class );
			if ( ! $reader instanceof ProspectiveReleaseCandidateReader || ! $facade instanceof NativeProspectiveReleaseFacade ) {
				throw new RuntimeException( 'Core container did not return release reader or facade.' );
			}
			$request = array(
				'provider'      => 'bb',
				'repository'    => $pkg_repo,
				'credential_id' => '',
				'branch'        => 'main',
			);
			$list    = $reader->read( 'plugin', $request, 'stable' );
			$assert( $list->successful() && 'release_candidates_available' === $list->code(), 'Bitbucket release listing failed: ' . $list->code() );
			$candidates = $list->data()['candidates'] ?? null;
			$candidate  = is_array( $candidates ) ? ( $candidates[0] ?? null ) : null;
			$assert(
				is_array( $candidate )
				&& 'v1.0.0' === ( $candidate['release_id'] ?? null )
				&& 'v1.0.0' === ( $candidate['tag'] ?? null )
				&& '1.0.0' === ( $candidate['version'] ?? null ),
				'Bitbucket release candidate projection is invalid.'
			);

			$inspect = $facade->inspect( 'plugin', $request, 'v1.0.0', 'v1.0.0', 'stable' );
			$assert( $inspect->successful() && 'release_ready' === $inspect->code(), 'Bitbucket release inspection failed: ' . $inspect->code() );
			$fingerprint = $inspect->data()['fingerprint'] ?? null;
			if ( ! is_string( $fingerprint ) || 1 !== preg_match( '/\Av2:[a-f0-9]{64}\z/D', $fingerprint ) ) {
				throw new RuntimeException( 'Bitbucket release fingerprint is invalid.' );
			}

			// Record run-owned fixture custody only after confirming target absence and immediately before install mutates disk/DB.
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Disposable proof writes its run-owned custody marker directly inside the temp archive root.
			$wrote_marker = file_put_contents( $owned_marker, $pkg_identifier . "\n" );
			$assert( false !== $wrote_marker && is_file( $owned_marker ) && ! is_link( $owned_marker ), 'Unable to write Bitbucket smoke ownership marker.' );

			$install = $facade->install( 'plugin', $request, 'v1.0.0', 'v1.0.0', $fingerprint, 'stable' );
			$assert( $install->successful() && 'installed' === $install->code(), 'Bitbucket release install failed: ' . $install->code() );

			$installed_headers = get_plugin_data( $pkg_dir . '/' . $pkg_slug . '.php', false, false );
			$package           = $plugins->booster_plugin_from_file( $pkg_identifier );
			$assert(
				'1.0.0' === ( $installed_headers['Version'] ?? '' )
				&& ! is_plugin_active( $pkg_identifier )
				&& PackageSource::RELEASE_ASSET === $package->get_source()
				&& 'bb' === $package->get_provider_code()
				&& '1.0.0' === $package->get_version()
				&& 2 === $counts->hop1
				&& 2 === $counts->hop2,
				'Bitbucket installed package readback or 302 redirect verification failed.'
			);
			echo 'Bitbucket release v1.0.0 inspect and install passed.' . PHP_EOL;
			return;
		}

		// Phase: `update` in a fresh PHP process after v1.0.0 install.
		$registrar = $container->make( ManagedReleaseTargetRegistrar::class );
		if ( ! $registrar instanceof ManagedReleaseTargetRegistrar ) {
			throw new RuntimeException( 'Core container did not return ManagedReleaseTargetRegistrar.' );
		}
		$target = $registrar->target( 'plugin', $pkg_identifier );
		$assert( $target instanceof RepositoryReleaseNativeTarget && $target->status()->active, 'ManagedReleaseTargetRegistrar did not activate adopted Bitbucket target.' );

		delete_site_transient( 'update_plugins' );
		wp_update_plugins();
		$updates = get_site_transient( 'update_plugins' );
		$offer   = is_object( $updates ) && isset( $updates->response[ $pkg_identifier ] ) ? $updates->response[ $pkg_identifier ] : null;
		if ( is_array( $offer ) ) {
			$offer = (object) $offer;
		}
		$assert( is_object( $offer ) && '1.1.0' === ( $offer->new_version ?? null ), 'WordPress did not discover Bitbucket v1.1.0 release update offer.' );

		$upgrade_result = ( new Plugin_Upgrader( new Bulk_Plugin_Upgrader_Skin() ) )->bulk_upgrade(
			array( $pkg_identifier ),
			array( 'clear_update_cache' => false )
		);
		$assert(
			is_array( $upgrade_result ) && is_array( $upgrade_result[ $pkg_identifier ] ?? null ),
			'Native Plugin_Upgrader failed to update Bitbucket release package.'
		);
		$upgraded_headers = get_plugin_data( $pkg_dir . '/' . $pkg_slug . '.php', false, false );
		$assert(
			'1.1.0' === ( $upgraded_headers['Version'] ?? '' )
			&& ! is_plugin_active( $pkg_identifier )
			&& 1 === $counts->hop1
			&& 1 === $counts->hop2,
			'Bitbucket release update readback or 302 redirect verification failed.'
		);
		echo 'Bitbucket release v1.1.0 native update passed.' . PHP_EOL;
	} finally {
		remove_filter( 'pre_http_request', $http, PHP_INT_MIN );
	}
} )();
