<?php
/**
 * Unit tests for WordPressPackageRemovalGateway deletion postconditions, path guards, and native cache cleanup.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\PackageRemoval;

use Closure;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\PackageRemoval\WordPressPackageRemovalGateway;
use RAN\Tests\Support\AssertsExceptions;
use ReflectionClassConstant;
use RuntimeException;

/** Verifies WordPressPackageRemovalGateway native cache cleanup, deletion postconditions, path safety, and fingerprints. */
final class WordPressPackageRemovalGatewayTest extends TestCase {
	use AssertsExceptions;

	private WordPressPackageRemovalGateway $gateway;

	#[Before]
	protected function set_up_gateway_stubs(): void {
		require_once __DIR__ . '/WordPressPackageRemovalGatewayWordPressFunctions.php';
		require_once __DIR__ . '/InstalledThemeFixture.php';
		$this->reset_gateway_state();
		$this->gateway = new WordPressPackageRemovalGateway();
	}

	#[After]
	protected function reset_gateway_state(): void {
		unset(
			$GLOBALS['ran_booster_package_removal_gateway_events'],
			$GLOBALS['ran_booster_package_removal_gateway_result'],
			$GLOBALS['ran_booster_package_removal_transients'],
			$GLOBALS['ran_booster_package_removal_transient_failure'],
			$GLOBALS['ran_booster_cached_theme_targets'],
			$GLOBALS['ran_booster_removed_theme_targets'],
			$GLOBALS['ran_booster_theme_files_removed']
		);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_native_delete_and_transient_invalidation_refresh_caches_without_plugin_root(): void {
		self::assertFalse( defined( 'WP_PLUGIN_DIR' ) );
		$this->assert_theme_cache_fresh_when_native_deletion_throws();
		$this->assert_native_transient_invalidation();
		$this->assert_plugin_inventory_refreshed_after_delete_attempts();
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_deletion_postconditions_path_safety_and_installed_fingerprints(): void {
		self::assertFalse( defined( 'WP_PLUGIN_DIR' ) );
		$base = sys_get_temp_dir() . '/ran-booster-removal-gateway-' . bin2hex( random_bytes( 8 ) );
		$root = $base . '/installed';
		self::make_dir( $root, true );
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Exercise the WordPress-owned installed root in this isolated process.
		define( 'WP_PLUGIN_DIR', $root );

		try {
			foreach ( array(
				fn () => $this->assert_recovery_absence_and_residuals( $root ),
				fn () => $this->assert_identifier_rules( $root ),
				fn () => $this->assert_physical_deletion_identity( $root ),
				fn () => $this->assert_installed_content_and_replacement( $root ),
				fn () => $this->assert_strict_child_path_rules( $root ),
				fn () => $this->assert_installed_link_confirmations( $base, $root ),
			) as $scenario ) {
				$this->run_root_scenario( $root, $scenario );
			}
		} finally {
			self::remove_tree( $base );
		}
	}

	private function assert_theme_cache_fresh_when_native_deletion_throws(): void {
		foreach ( array( false, true ) as $physically_gone ) {
			$this->reset_gateway_state();
			$GLOBALS['ran_booster_cached_theme_targets']           = array();
			$GLOBALS['ran_booster_removed_theme_targets']          = array();
			$GLOBALS['ran_booster_theme_files_removed']            = $physically_gone;
			$GLOBALS['ran_booster_package_removal_gateway_result'] = new RuntimeException( 'Native hook threw.' );

			$original = \RAN\PackageRemoval\wp_get_theme( 'example' );
			$other    = \RAN\PackageRemoval\wp_get_theme( 'unrelated' );
			self::assertTrue( $original->exists() );
			self::assert_throws( RuntimeException::class, fn (): bool => $this->gateway->delete_theme( 'example' ) );
			self::assertSame( ! $physically_gone, \RAN\PackageRemoval\wp_get_theme( 'example' )->exists() );
			self::assertSame( $other, \RAN\PackageRemoval\wp_get_theme( 'unrelated' ) );
			self::assertSame( array( array( 'delete_theme', 'example' ), array( 'theme_cache_delete', 'example' ) ), $GLOBALS['ran_booster_package_removal_gateway_events'] );
		}
	}

	private function assert_native_transient_invalidation(): void {
		$this->reset_gateway_state();
		foreach ( array(
			'plugin' => 'example/example.php',
			'theme'  => 'example',
		) as $type => $identifier ) {
			$name   = 'plugin' === $type ? 'update_plugins' : 'update_themes';
			$before = (object) array(
				'response'                               => array_combine( array( $identifier, 'other' ), array( (object) array( 'version' => '2' ), (object) array( 'version' => '3' ) ) ),
				'no_update'                              => array_combine( array( $identifier, 'other' ), array( 'old', 'keep' ) ),
				'ran_wp_release_updater_metadata_offers' => array_combine( array( $identifier, 'other' ), array( array( 'checked' => '1' ), array( 'checked' => '1' ) ) ),
				'last_checked'                           => 123,
			);
			$GLOBALS['ran_booster_package_removal_transients'][ $name ] = $before;
			$this->gateway->invalidate_native_target( $type, $identifier );
			$expected = clone $before;
			unset( $expected->response[ $identifier ], $expected->no_update[ $identifier ], $expected->ran_wp_release_updater_metadata_offers[ $identifier ] );
			self::assertEquals( $expected, $GLOBALS['ran_booster_package_removal_transients'][ $name ] );
		}

		// The updater only prunes targets it still declares, so a departed target's metadata offer is removed here.
		$source = self::read_bytes( dirname( __DIR__, 2 ) . '/vendor/rocketsarenostalgic/wp-release-updater/src/WordPress/NativeOfferProjection.php' );
		if ( 1 !== preg_match( "/const CACHE_PROPERTY\\s*=\\s*'([a-z_]+)';/", $source, $match ) ) {
			self::fail( 'The vendored updater no longer declares its metadata offer cache.' );
		}
		self::assertSame( $match[1], ( new ReflectionClassConstant( WordPressPackageRemovalGateway::class, 'UPDATER_METADATA_OFFERS' ) )->getValue() );

		foreach ( array(
			array( 'response' => array( 'example/example.php' => 'old' ) ),
			array( 'ran_wp_release_updater_metadata_offers' => array( 'example/example.php' => array( 'checked' => '1' ) ) ),
		) as $transient_payload ) {
			$this->reset_gateway_state();
			$GLOBALS['ran_booster_package_removal_transients']['update_plugins'] = (object) $transient_payload;
			$GLOBALS['ran_booster_package_removal_transient_failure']            = true;
			self::assert_throws( RuntimeException::class, fn () => $this->gateway->invalidate_native_target( 'plugin', 'example/example.php' ) );
		}
	}

	private function assert_plugin_inventory_refreshed_after_delete_attempts(): void {
		$expected_events = array( array( 'delete', array( 'example/example.php' ) ), array( 'clean', false ) );
		foreach ( array( true, false ) as $deleted ) {
			$this->reset_gateway_state();
			$GLOBALS['ran_booster_package_removal_gateway_result'] = $deleted;
			self::assertSame( $deleted, $this->gateway->delete_plugin( 'example/example.php' ) );
			self::assertSame( $expected_events, $GLOBALS['ran_booster_package_removal_gateway_events'] );
		}

		$this->reset_gateway_state();
		$GLOBALS['ran_booster_package_removal_gateway_result'] = new RuntimeException( 'Fixture deletion failed.' );
		self::assert_throws( RuntimeException::class, fn (): bool => $this->gateway->delete_plugin( 'example/example.php' ), 'Expected the WordPress deletion failure.', 'Fixture deletion failed.' );
		self::assertSame( $expected_events, $GLOBALS['ran_booster_package_removal_gateway_events'] );
	}

	private function assert_recovery_absence_and_residuals( string $root ): void {
		foreach ( array( array( 'plugin', 'target/main.php' ), array( 'plugin', 'single.php' ), array( 'theme', 'target' ) ) as [$type, $identifier] ) {
			$absent = $this->gateway->deletion_postcondition( $type, $identifier, true );
			self::assertTrue( $absent() );
			$target = $root . '/' . ( 'single.php' === $identifier ? 'single.php' : 'target' );
			self::make_dir( $target );
			self::assertFalse( $absent() );
			self::remove_dir( $target );
			self::assert_broken_symlink_blocks_absence( $absent, $root, $target );
			self::assertTrue( $absent() );
		}

		$absent = $this->gateway->deletion_postcondition( 'theme', 'target', true );
		self::make_dir( $root . '/TARGET' );
		self::assertFalse( $absent() );
		self::remove_dir( $root . '/TARGET' );

		foreach ( array( '../outside', '/outside', 'target/../outside', './target' ) as $unsafe ) {
			self::assertStringContainsString( 'unsafe', self::assert_throws( RuntimeException::class, fn () => $this->gateway->deletion_postcondition( 'theme', $unsafe, true ), 'Unsafe absent target accepted.' )->getMessage() );
		}
		self::assert_root_replacement_refused( $absent, $root, $root . '.old', 'Changed root accepted.', 'changed' );
	}

	private function assert_identifier_rules( string $root ): void {
		self::make_dir( $root . '/parent' );
		// A nested theme, a root-level plugin file and a Windows-reserved theme folder are all listable by WordPress.
		foreach ( array( array( 'theme', 'parent/child' ), array( 'plugin', 'hello.php' ), array( 'theme', 'aux' ) ) as [$type, $identifier] ) {
			self::assertTrue( ( $this->gateway->deletion_postcondition( $type, $identifier, true ) )() );
		}
		foreach ( array( 'hello', 'folder/readme' ) as $unsafe ) {
			self::assert_throws( RuntimeException::class, fn () => $this->gateway->deletion_postcondition( 'plugin', $unsafe, true ), $unsafe, 'The exact deletion target is unsafe.' );
		}
	}

	private function assert_physical_deletion_identity( string $root ): void {
		foreach ( array( array( 'plugin', 'root.php' ), array( 'plugin', 'package/main.php' ), array( 'plugin', 'nested/package/main.php' ), array( 'theme', 'theme' ), array( 'theme', 'nested/theme' ) ) as [$type, $identifier] ) {
			$directory = 'theme' === $type || '.' !== dirname( $identifier );
			$target    = $root . '/' . ( 'plugin' === $type && '.' !== dirname( $identifier ) ? dirname( $identifier ) : $identifier );
			if ( ! is_dir( dirname( $target ) ) ) {
				self::make_dir( dirname( $target ), true );
			}
			if ( $directory ) {
				self::make_dir( $target );
			}
			$metadata = $directory ? $target . '/metadata' : $target;
			self::write_bytes( $metadata, 'genuine fixture bytes' );

			$absent = $this->gateway->deletion_postcondition( $type, $identifier );
			self::assertFalse( $absent(), $identifier );
			self::unlink_path( $metadata );
			if ( $directory ) {
				self::assertFalse( $absent(), 'Missing metadata is not complete directory deletion.' );
				self::remove_dir( $target );
			}
			self::assertTrue( $absent(), $identifier );
			self::assert_broken_symlink_blocks_absence( $absent, $root, $target, 'A broken replacement link is still a target entry.' );
		}

		self::make_dir( $root . '/nested/theme' );
		self::make_symlink( $root . '/nested', $root . '/linked' );
		self::assert_throws( RuntimeException::class, fn () => $this->gateway->deletion_postcondition( 'theme', 'linked/theme' ), 'A linked parent is refused before mutation.' );
		self::unlink_path( $root . '/linked' );
		self::remove_dir( $root . '/nested/theme' );

		self::make_dir( $root . '/package' );
		$absent = $this->gateway->deletion_postcondition( 'theme', 'package' );
		self::remove_dir( $root . '/package' );
		self::assert_root_replacement_refused( $absent, $root, $root . '.original', 'A replacement root cannot establish absence.' );
	}

	private function assert_installed_content_and_replacement( string $root ): void {
		self::make_dir( $root . '/example' );
		$file = $root . '/example/example.php';
		self::write_bytes( $file, '<?php // original' );
		$original = $this->gateway->installed_fingerprint( 'plugin', 'example/example.php' );

		self::write_bytes( $file, '<?php // changed' );
		$changed = $this->gateway->installed_fingerprint( 'plugin', 'example/example.php' );
		self::assertNotSame( $original, $changed );

		self::write_bytes( $file . '.replacement', '<?php // changed' );
		self::rename_path( $file . '.replacement', $file );
		self::assertNotSame( $changed, $this->gateway->installed_fingerprint( 'plugin', 'example/example.php' ) );
	}

	private function assert_strict_child_path_rules( string $root ): void {
		self::make_dir( $root . '/example' );
		// A real drive-shaped entry ensures only validate_file() can refuse it.
		self::make_dir( $root . '/C:example' );
		self::make_symlink( $root . '/example', $root . '/link_inside' );

		self::assertTrue( $this->gateway->theme_path_is_safe( 'example' ) );
		self::assertTrue( $this->gateway->plugin_path_is_safe( 'example/example.php' ) );
		// Each entry exists and resolves inside the root: the root itself, a traversal back inside, a drive path and a trailing-slash link.
		foreach ( array( '', '.', 'example/..', 'example/../../' . basename( $root ) . '/example', 'C:example', 'link_inside/' ) as $unsafe ) {
			self::assertFalse( $this->gateway->theme_path_is_safe( $unsafe ), 'Refused: ' . $unsafe );
		}
		self::assertFalse( $this->gateway->plugin_path_is_safe( 'example/../root.php' ), 'A plugin folder that resolves to the root is refused.' );
	}

	private function assert_installed_link_confirmations( string $base, string $root ): void {
		foreach ( array( 'plugin', 'theme' ) as $type ) {
			foreach ( array( 'main', 'directory', 'root' ) as $component ) {
				$this->reset_gateway_state();
				$main       = 'plugin' === $type ? 'example.php' : 'style.css';
				$identifier = 'plugin' === $type ? 'example/example.php' : 'example';
				$suffix     = match ( $component ) {
					'root'      => '',
					'directory' => '/example',
					default     => '/example/' . $main,
				};
				$link = $root . $suffix;

				try {
					foreach ( array( 'original', 'replacement' ) as $tree ) {
						self::make_dir( $base . '/' . $tree . '/example', true );
						self::write_bytes( $base . '/' . $tree . '/example/' . $main, 'identical installed bytes' );
					}
					if ( 'root' === $component ) {
						self::remove_dir( $root );
					} elseif ( 'main' === $component ) {
						self::make_dir( $root . '/example' );
					}

					self::make_symlink( $base . '/original' . $suffix, $link );
					$original = $this->gateway->installed_fingerprint( $type, $identifier );
					self::assertSame( $original, $this->gateway->installed_fingerprint( $type, $identifier ) );
					self::assertSame( array_fill( 0, 2, array( 'plugin' === $type ? 'clean' : 'clean_themes', false ) ), $GLOBALS['ran_booster_package_removal_gateway_events'], 'Each installed confirmation refreshes its inventory without clearing unrelated update offers.' );
					if ( 'directory' === $component || 'root' === $component ) {
						self::assertFalse( 'plugin' === $type ? $this->gateway->plugin_path_is_safe( $identifier ) : $this->gateway->theme_path_is_safe( $identifier ) );
					}

					self::swap_symlink( $base . '/original' . $suffix, $link );
					$swapped = $this->gateway->installed_fingerprint( $type, $identifier );
					self::assertNotSame( $original, $swapped, 'Replacing the link to the same target changes confirmation.' );

					self::swap_symlink( $base . '/replacement' . $suffix, $link );
					self::assertNotSame( $swapped, $this->gateway->installed_fingerprint( $type, $identifier ), 'Retargeting to identical bytes changes confirmation.' );
					self::assertSame( 'identical installed bytes', self::read_bytes( $base . '/original/example/' . $main ) );

					self::unlink_path( $base . '/replacement/example/' . $main );
					self::assert_throws( RuntimeException::class, fn (): string => $this->gateway->installed_fingerprint( $type, $identifier ) );
				} finally {
					foreach ( array( $link . '.next', $root, $base . '/original', $base . '/replacement' ) as $path ) {
						self::remove_tree( $path );
					}
					self::make_dir( $root );
				}
			}
		}
	}

	/** @param Closure(): void $scenario */
	private function run_root_scenario( string $root, Closure $scenario ): void {
		$this->reset_gateway_state();
		self::assertSame( array( '.', '..' ), scandir( $root ) );
		try {
			$scenario();
		} finally {
			self::remove_tree( $root );
			self::make_dir( $root );
			$this->reset_gateway_state();
		}
	}

	/** @param Closure(): bool $absent */
	private static function assert_broken_symlink_blocks_absence( Closure $absent, string $root, string $target, string $message = '' ): void {
		self::make_symlink( $root . '/missing', $target );
		self::assertFalse( $absent(), $message );
		self::unlink_path( $target );
	}

	/** @param Closure(): bool $absent */
	private static function assert_root_replacement_refused( Closure $absent, string $root, string $backup, string $message, ?string $expected_substring = null ): void {
		self::rename_path( $root, $backup );
		try {
			self::make_dir( $root );
			$failure = self::assert_throws( RuntimeException::class, $absent, $message );
			if ( null !== $expected_substring ) {
				self::assertStringContainsString( $expected_substring, $failure->getMessage() );
			}
		} finally {
			self::remove_tree( $root );
			if ( is_dir( $backup ) ) {
				self::rename_path( $backup, $root );
			}
		}
	}

	private static function remove_tree( string $path ): void {
		if ( is_link( $path ) || is_file( $path ) ) {
			self::unlink_path( $path );
			return;
		}
		if ( ! is_dir( $path ) ) {
			return;
		}
		$entries = scandir( $path );
		self::assertIsArray( $entries );
		foreach ( array_diff( $entries, array( '.', '..' ) ) as $entry ) {
			self::remove_tree( $path . '/' . $entry );
		}
		self::remove_dir( $path );
	}

	private static function swap_symlink( string $target, string $link ): void {
		self::make_symlink( $target, $link . '.next' );
		self::rename_path( $link . '.next', $link );
	}

	private static function make_dir( string $path, bool $recursive = false ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Disposable local filesystem fixture requires exact inode, directory, and link topology.
		self::assertTrue( mkdir( $path, 0700, $recursive ), $path );
	}

	private static function remove_dir( string $path ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove only disposable test-owned directories.
		self::assertTrue( rmdir( $path ), $path );
	}

	private static function write_bytes( string $path, string $contents ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write exact fixture bytes without WordPress filesystem indirection.
		self::assertSame( strlen( $contents ), file_put_contents( $path, $contents ), $path );
	}

	private static function read_bytes( string $path ): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read local fixture or vendored source file, not a remote URL.
		$contents = file_get_contents( $path );
		self::assertIsString( $contents, $path );
		return $contents;
	}

	private static function unlink_path( string $path ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only disposable test-owned files or symlinks.
		self::assertTrue( unlink( $path ), $path );
	}

	private static function rename_path( string $from, string $to ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Atomic local rename for inode-replacement and link-swap assertions.
		self::assertTrue( rename( $from, $to ), $from );
	}

	private static function make_symlink( string $target, string $link ): void {
		self::assertTrue( symlink( $target, $link ), $link );
	}
}
