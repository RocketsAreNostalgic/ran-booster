<?php
/**
 * Process-isolated installed compatibility header containment and FS_METHOD passive-safety tests for PackageStatusProjection.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\Attributes\{PreserveGlobalState, RunInSeparateProcess};
use RAN\Admin\{PackagePagePresenter, PackageStatusProjection};
use RAN\Deployment\DeploymentPolicy;
use RAN\{Package, PackageSource};
use RAN\Tests\Admin\Support\PackageStatusProjectionTestCase;

/** Verifies installed-header symlink containment and passive FS_METHOD warning behavior without probing the filesystem. */
final class PackageReleaseEnvironmentReadinessTest extends PackageStatusProjectionTestCase {

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_installed_requirement_incompatible_formats_versions_and_fails_closed_on_symlinks(): void {
		$base_dir     = sys_get_temp_dir() . '/ran-booster-installed-compat-' . bin2hex( random_bytes( 6 ) );
		$plugins_dir  = $base_dir . '/plugins';
		$themes_dir   = $base_dir . '/themes';
		$outside_file = $base_dir . '/outside.php';
		foreach ( array( 'demo-php', 'demo-wp', 'demo-both' ) as $slug ) {
			$this->write_fixture_file( $plugins_dir . '/' . $slug . '/' . $slug . '.php', "<?php\n" );
		}
		$this->write_fixture_file( $outside_file, "<?php\n" );
		$this->ensure_dir( $plugins_dir . '/demo-link' );
		symlink( $outside_file, $plugins_dir . '/demo-link/demo-link.php' );
		$this->write_fixture_file( $themes_dir . '/demo-theme/style.css', "/* Theme Name: Demo Theme */\n" );
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		define( 'WP_PLUGIN_DIR', $plugins_dir ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Isolated WP constant fixture.
		$GLOBALS['ran_booster_credential_usage_theme_roots'] = array( 'demo-theme' => $themes_dir );
		$GLOBALS['wp_version']                               = '6.7.2'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Pins simulated WP version.
		$site_php = 1 === preg_match( '/\A(\d+(?:\.\d+){1,3}(?:-(?:alpha|beta|rc)\d*(?:\.\d+)*)?)/i', trim( PHP_VERSION ), $m ) ? $m[1] : PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '.' . PHP_RELEASE_VERSION;
		$generic  = 'This site does not meet the PHP or WordPress version required by the installed package header.';

		try {
			$run = function ( string $type, string $id, array $headers ): array {
				$package_type                                     = 'theme' === $type ? 'theme' : 'plugin';
				$GLOBALS['ran_booster_admin_view_plugin_headers'] = $headers;
				$status = $this->release_status( $package_type, $id, failure_code: 'github_updater_installed_requirement_incompatible' );
				$ready  = PackageStatusProjection::release_readiness( 'package_page', $package_type, $status->eligibility(), $status, null, DeploymentPolicy::MANUAL );
				return array_column( $ready['gates'], null, 'key' );
			};

			$php_gates = $run( 'plugin', 'demo-php/demo-php.php', array( 'requires_php' => '9.4' ) );
			self::assertSame( array( 'is-error', 'The installed package requires PHP 9.4 (this site runs PHP ' . $site_php . ').', 'is-pending' ), array( $php_gates['installed_identity']['state'], $php_gates['installed_identity']['message'], $php_gates['repository_access']['state'] ), 'php mismatch gate states' );
			$both_headers = array(
				'requires_php'       => '9.4',
				'requires_wordpress' => '9.8',
			);
			foreach ( array(
				'wp mismatch'     => array( 'plugin', 'demo-wp/demo-wp.php', array( 'requires_wordpress' => '9.8' ), 'The installed package requires WordPress 9.8 (this site runs WordPress 6.7.2).' ),
				'both mismatch'   => array( 'plugin', 'demo-both/demo-both.php', $both_headers, 'The installed package requires WordPress 9.8 (this site runs WordPress 6.7.2). The installed package requires PHP 9.4 (this site runs PHP ' . $site_php . ').' ),
				'invalid version' => array( 'plugin', 'demo-php/demo-php.php', array( 'requires_php' => '9.4-evil.example' ), $generic ),
				'missing plugin'  => array( 'plugin', 'missing/missing.php', array( 'requires_php' => '9.4' ), $generic ),
				'symlink escape'  => array( 'plugin', 'demo-link/demo-link.php', array( 'requires_php' => '9.4' ), $generic ),
				'theme mismatch'  => array( 'theme', 'demo-theme', array( 'requires_wordpress' => '9.8' ), 'The installed package requires WordPress 9.8 (this site runs WordPress 6.7.2).' ),
			) as $label => [$type, $id, $headers, $expected] ) {
				self::assertSame( $expected, $run( $type, $id, $headers )['installed_identity']['message'], $label );
			}
		} finally {
			unset( $GLOBALS['ran_booster_credential_usage_theme_roots'] );
			$this->remove_path( $base_dir );
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_passive_projections_avoid_get_filesystem_method_and_warn_on_non_direct_fs_method(): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		self::assertFalse( defined( 'FS_METHOD' ) );
		$GLOBALS['ran_booster_test_fs_method_calls'] = 0;
		$stub                                        = sys_get_temp_dir() . '/ran-booster-fs-canary-' . bin2hex( random_bytes( 8 ) ) . '.php';
		$this->write_fixture_file( $stub, "<?php\nfunction get_filesystem_method(): string { ++\$GLOBALS['ran_booster_test_fs_method_calls']; return 'ftpext'; }\n" );
		require_once $stub;

		try {
			$status    = $this->release_status( 'plugin', 'example/example.php' );
			$checked   = array(
				'id'         => 9,
				'status'     => 'succeeded',
				'reason'     => 'no_newer_candidate',
				'checked_at' => 1795000000,
			);
			$providers = array(
				'default_provider' => 'gh',
				'providers'        => array( $this->provider_row( true, true, true, array() ) ),
			);
			$branch    = $this->make_package( 'plugin', 'br/br.php', 'Br' );
			$release   = $this->make_package( 'plugin', 'rel/rel.php', 'Rel', source: PackageSource::RELEASE_ASSET, source_revision: 2 );
			$readiness = static fn ( bool $switch_panel = false ): array => PackageStatusProjection::release_readiness( $switch_panel ? 'switch_panel' : 'package_page', 'plugin', $status->eligibility(), $status, $checked, DeploymentPolicy::MANUAL );
			$edit      = static fn ( Package $package, string $source ): array => PackageStatusProjection::edit(
				$package,
				PackagePagePresenter::plugin(),
				$providers,
				null,
				array(
					'current'     => $source,
					'selected'    => $source,
					'unavailable' => false,
				),
				false
			);

			// When FS_METHOD is unset, passive projections emit no warning and never probe get_filesystem_method().
			$ready = $readiness();
			self::assertSame( array( array(), true ), array( $ready['warnings'], $ready['is_ready'] ), 'unset FS_METHOD release readiness' );
			self::assertArrayNotHasKey( 'direct_filesystem_warning', $edit( $release, 'release_asset' ), 'unset FS_METHOD release edit' );
			self::assertSame( 0, $GLOBALS['ran_booster_test_fs_method_calls'], 'unset FS_METHOD skips probe' );

			// Non-direct FS_METHOD warns on release package_page and branch edit with manage_options link gating.
			define( 'FS_METHOD', 'ftpext' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Exercises WP constant.
			$diagnostics_url = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting&panel=diagnostics';
			$ready           = $readiness();
			self::assertSame( array( false, 'medium', 'direct_filesystem_unavailable', $diagnostics_url, 'Open Diagnostics' ), array( $ready['is_ready'], $ready['badge_intent'], $ready['warnings'][0]['key'], $ready['warnings'][0]['fix_url'], $ready['warnings'][0]['fix_label'] ), 'ftpext package_page warning' );
			self::assertStringContainsString( 'FS_METHOD is set to ftpext in wp-config.php', $ready['warnings'][0]['message'], 'ftpext package_page message' );
			self::assertSame( array(), $readiness( true )['warnings'], 'switch_panel omits warning' );

			$branch_edit = $edit( $branch, 'branch' );
			self::assertSame( array( 'direct_filesystem_unavailable', $diagnostics_url, 'Open Diagnostics' ), array( $branch_edit['direct_filesystem_warning']['key'], $branch_edit['direct_filesystem_warning']['fix_url'], $branch_edit['direct_filesystem_warning']['fix_label'] ), 'ftpext branch edit warning' );
			self::assertArrayNotHasKey( 'direct_filesystem_warning', $edit( $release, 'release_asset' ), 'ftpext release edit omits duplicate' );

			// Without manage_options, Diagnostics link is omitted on both release_readiness and branch edit.
			$GLOBALS['ran_booster_test_capabilities'] = array( 'manage_options' => false );
			self::assertNull( $readiness()['warnings'][0]['fix_url'], 'unauthorized release_readiness' );
			self::assertNull( $edit( $branch, 'branch' )['direct_filesystem_warning']['fix_url'], 'unauthorized branch edit' );
			self::assertSame( 0, $GLOBALS['ran_booster_test_fs_method_calls'], 'ftpext skips probe' );
		} finally {
			$this->remove_path( $stub );
		}
	}

	private function ensure_dir( string $dir ): void {
		if ( ! is_dir( $dir ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated test fixture directory.
			mkdir( $dir, 0700, true );
		}
	}

	private function write_fixture_file( string $path, string $contents ): void {
		$this->ensure_dir( dirname( $path ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Isolated test fixture file.
		file_put_contents( $path, $contents );
	}

	private function remove_path( string $path ): void {
		if ( is_dir( $path ) && ! is_link( $path ) ) {
			foreach ( (array) glob( $path . '/*' ) as $child ) {
				$this->remove_path( (string) $child );
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Isolated test fixture cleanup.
			rmdir( $path );
			return;
		}
		if ( is_file( $path ) || is_link( $path ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Isolated test fixture cleanup.
			unlink( $path );
		}
	}
}
