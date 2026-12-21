<?php
/**
 * Process-isolated installed compatibility header containment and FS_METHOD passive-safety tests for PackageStatusProjection.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\Attributes\{PreserveGlobalState, RunTestsInSeparateProcesses};
use RAN\Admin\{PackagePagePresenter, PackageStatusProjection};
use RAN\Deployment\DeploymentPolicy;
use RAN\PackageSource;
use RAN\Tests\Admin\Support\PackageStatusProjectionTestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
final class PackageReleaseEnvironmentReadinessTest extends PackageStatusProjectionTestCase {

	public function test_installed_requirement_incompatible_formats_versions_and_fails_closed_on_symlinks(): void {
		$base_dir     = sys_get_temp_dir() . '/ran-booster-installed-compat-' . bin2hex( random_bytes( 6 ) );
		$plugins_dir  = $base_dir . '/plugins';
		$themes_dir   = $base_dir . '/themes';
		$outside_file = $base_dir . '/outside.php';
		foreach ( array( 'demo-php', 'demo-wp', 'demo-both' ) as $slug ) {
			mkdir( $plugins_dir . '/' . $slug, 0700, true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated fixture.
			file_put_contents( $plugins_dir . '/' . $slug . '/' . $slug . '.php', "<?php\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Isolated fixture.
		}
		mkdir( $plugins_dir . '/demo-link', 0700, true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated fixture.
		mkdir( $themes_dir . '/demo-theme', 0700, true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated fixture.
		file_put_contents( $outside_file, "<?php\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Isolated fixture.
		symlink( $outside_file, $plugins_dir . '/demo-link/demo-link.php' );
		file_put_contents( $themes_dir . '/demo-theme/style.css', "/* Theme Name: Demo Theme */\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Isolated fixture.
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
				$gates  = array();
				foreach ( $ready['gates'] as $gate ) {
					$gates[ $gate['key'] ] = $gate;
				}
				return $gates;
			};

			$php_g = $run( 'plugin', 'demo-php/demo-php.php', array( 'requires_php' => '9.4' ) );
			self::assertSame( array( 'is-error', 'The installed package requires PHP 9.4 (this site runs PHP ' . $site_php . ').', 'is-pending' ), array( $php_g['installed_identity']['state'], $php_g['installed_identity']['message'], $php_g['repository_access']['state'] ) );
			self::assertSame( 'The installed package requires WordPress 9.8 (this site runs WordPress 6.7.2).', $run( 'plugin', 'demo-wp/demo-wp.php', array( 'requires_wordpress' => '9.8' ) )['installed_identity']['message'] );
			self::assertSame( 'The installed package requires WordPress 9.8 (this site runs WordPress 6.7.2). The installed package requires PHP 9.4 (this site runs PHP ' . $site_php . ').', $run( 'plugin', 'demo-both/demo-both.php', array_combine( array( 'requires_php', 'requires_wordpress' ), array( '9.4', '9.8' ) ) )['installed_identity']['message'] );
			self::assertSame( $generic, $run( 'plugin', 'demo-php/demo-php.php', array( 'requires_php' => '9.4-evil.example' ) )['installed_identity']['message'] );
			self::assertSame( $generic, $run( 'plugin', 'missing/missing.php', array( 'requires_php' => '9.4' ) )['installed_identity']['message'] );
			self::assertSame( $generic, $run( 'plugin', 'demo-link/demo-link.php', array( 'requires_php' => '9.4' ) )['installed_identity']['message'] );
			self::assertSame( 'The installed package requires WordPress 9.8 (this site runs WordPress 6.7.2).', $run( 'theme', 'demo-theme', array( 'requires_wordpress' => '9.8' ) )['installed_identity']['message'] );
		} finally {
			unset( $GLOBALS['ran_booster_credential_usage_theme_roots'] );
			foreach ( array( 'demo-php/demo-php.php', 'demo-wp/demo-wp.php', 'demo-both/demo-both.php', 'demo-link/demo-link.php' ) as $rel ) {
				@unlink( $plugins_dir . '/' . $rel ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.unlink_unlink -- Cleanup.
				@rmdir( dirname( $plugins_dir . '/' . $rel ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Cleanup.
			}
			@unlink( $themes_dir . '/demo-theme/style.css' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.unlink_unlink -- Cleanup.
			@rmdir( $themes_dir . '/demo-theme' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Cleanup.
			@unlink( $outside_file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.unlink_unlink -- Cleanup.
			foreach ( array( $plugins_dir, $themes_dir, $base_dir ) as $dir ) {
				@rmdir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Cleanup.
			}
		}
	}

	public function test_passive_projections_never_invoke_get_filesystem_method_when_constant_unset(): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		$stub = $this->install_fs_method_canary();
		try {
			$status  = $this->release_status( 'plugin', 'example/example.php' );
			$checked = array_combine( array( 'id', 'status', 'reason', 'checked_at' ), array( 9, 'succeeded', 'no_newer_candidate', 1795000000 ) );
			$ready   = PackageStatusProjection::release_readiness( 'package_page', 'plugin', $status->eligibility(), $status, $checked, DeploymentPolicy::MANUAL );
			self::assertSame( array( array(), true ), array( $ready['warnings'], $ready['is_ready'] ) );

			$prov = array_combine( array( 'default_provider', 'providers' ), array( 'gh', array( $this->provider_row( true, true, true, array() ) ) ) );
			$rel  = $this->make_package( 'plugin', 'rel/rel.php', 'Rel', source: PackageSource::RELEASE_ASSET, source_revision: 2 );
			$edit = PackageStatusProjection::edit( $rel, PackagePagePresenter::plugin(), $prov, null, array_combine( array( 'current', 'selected', 'unavailable' ), array( 'release_asset', 'release_asset', false ) ), false );
			self::assertArrayNotHasKey( 'direct_filesystem_warning', $edit );
			self::assertSame( 0, $GLOBALS['ran_booster_test_fs_method_calls'] );
		} finally {
			unlink( $stub ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Canary cleanup.
		}
	}

	public function test_non_direct_fs_method_constant_warns_on_release_package_page_and_branch_edit_with_cap_gating(): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		define( 'FS_METHOD', 'ftpext' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Exercises WP constant.
		$stub = $this->install_fs_method_canary();
		try {
			$status  = $this->release_status( 'plugin', 'example/example.php' );
			$checked = array_combine( array( 'id', 'status', 'reason', 'checked_at' ), array( 9, 'succeeded', 'no_newer_candidate', 1795000000 ) );
			$diag    = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting&panel=diagnostics';

			// Release package_page warns with Diagnostics link; switch_panel omits warning; unauthorized omits link.
			$ready = PackageStatusProjection::release_readiness( 'package_page', 'plugin', $status->eligibility(), $status, $checked, DeploymentPolicy::MANUAL );
			self::assertSame( array( false, 'medium', 'direct_filesystem_unavailable', $diag, 'Open Diagnostics' ), array( $ready['is_ready'], $ready['badge_intent'], $ready['warnings'][0]['key'], $ready['warnings'][0]['fix_url'], $ready['warnings'][0]['fix_label'] ) );
			self::assertStringContainsString( 'FS_METHOD is set to ftpext in wp-config.php', $ready['warnings'][0]['message'] );
			self::assertSame( array(), PackageStatusProjection::release_readiness( 'switch_panel', 'plugin', $status->eligibility(), $status, $checked, DeploymentPolicy::MANUAL )['warnings'] );

			// Branch edit surfaces direct_filesystem_warning; release edit does not duplicate it.
			$prov   = array_combine( array( 'default_provider', 'providers' ), array( 'gh', array( $this->provider_row( true, true, true, array() ) ) ) );
			$branch = $this->make_package( 'plugin', 'br/br.php', 'Br' );
			$rel    = $this->make_package( 'plugin', 'rel/rel.php', 'Rel', source: PackageSource::RELEASE_ASSET, source_revision: 2 );
			$b_edit = PackageStatusProjection::edit( $branch, PackagePagePresenter::plugin(), $prov, null, array_combine( array( 'current', 'selected', 'unavailable' ), array( 'branch', 'branch', false ) ), false );
			self::assertSame( array( 'direct_filesystem_unavailable', $diag, 'Open Diagnostics' ), array( $b_edit['direct_filesystem_warning']['key'], $b_edit['direct_filesystem_warning']['fix_url'], $b_edit['direct_filesystem_warning']['fix_label'] ) );
			self::assertArrayNotHasKey( 'direct_filesystem_warning', PackageStatusProjection::edit( $rel, PackagePagePresenter::plugin(), $prov, null, array_combine( array( 'current', 'selected', 'unavailable' ), array( 'release_asset', 'release_asset', false ) ), false ) );

			// Without manage_options, Diagnostics link is omitted on both release_readiness and branch edit.
			$GLOBALS['ran_booster_test_capabilities'] = array( 'manage_options' => false );
			$no_cap_ready                             = PackageStatusProjection::release_readiness( 'package_page', 'plugin', $status->eligibility(), $status, $checked, DeploymentPolicy::MANUAL );
			$no_cap_edit                              = PackageStatusProjection::edit( $branch, PackagePagePresenter::plugin(), $prov, null, array_combine( array( 'current', 'selected', 'unavailable' ), array( 'branch', 'branch', false ) ), false );
			self::assertNull( $no_cap_ready['warnings'][0]['fix_url'] );
			self::assertNull( $no_cap_edit['direct_filesystem_warning']['fix_url'] );
			self::assertSame( 0, $GLOBALS['ran_booster_test_fs_method_calls'] );
		} finally {
			unlink( $stub ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Canary cleanup.
		}
	}

	private function install_fs_method_canary(): string {
		$GLOBALS['ran_booster_test_fs_method_calls'] = 0;
		$stub                                        = sys_get_temp_dir() . '/ran-booster-fs-canary-' . bin2hex( random_bytes( 8 ) ) . '.php';
		file_put_contents( $stub, "<?php\nfunction get_filesystem_method(): string { ++\$GLOBALS['ran_booster_test_fs_method_calls']; return 'ftpext'; }\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Canary double.
		require_once $stub;
		return $stub;
	}
}
