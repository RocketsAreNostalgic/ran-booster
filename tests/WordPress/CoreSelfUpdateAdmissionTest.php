<?php
/**
 * Activation-boundary fencing and descriptor-admission proofs for Core self-updates.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\WordPress;

use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\WordPress\CoreSelfUpdateNativeTarget;
use RAN\WordPress\ManagedReleaseUpdaterRegistrar;
use RAN\WordPress\ReleaseUpdaterBootstrap;

/** Exercises the real public release-updater lifecycle and extracted ran-booster.php admission guards. */
final class CoreSelfUpdateAdmissionTest extends TestCase {

	private const string CORE_IDENTIFIER = 'ran-booster/ran-booster.php';
	private const string CORE_REPO_ID    = '1319710173';

	private static string $source_root;
	private ?string $installed_file = null;

	private static function load_shims(): void {
		$root = getenv( 'RAN_BOOSTER_QUEUED_ADMISSION_ROOT' );
		$root = is_string( $root ) && '' !== $root ? $root : dirname( __DIR__, 2 );
		if ( ! is_dir( $root ) || ! is_file( $root . '/ran-booster.php' ) ) {
			throw new \RuntimeException( 'The queued-admission test source root is unavailable.' );
		}
		self::$source_root = $root;
		if ( defined( 'WP_PLUGIN_DIR' ) && str_starts_with( WP_PLUGIN_DIR, sys_get_temp_dir() . '/ran-booster-queued-admission-' ) ) {
			$GLOBALS['ran_booster_queued_admission_fixture_root'] = WP_PLUGIN_DIR;
		} elseif ( ! is_string( $GLOBALS['ran_booster_queued_admission_fixture_root'] ?? null ) ) {
			$random = bin2hex( random_bytes( 16 ) );
			$GLOBALS['ran_booster_queued_admission_fixture_root'] = sys_get_temp_dir() . '/ran-booster-queued-admission-' . $random;
		}

		require_once __DIR__ . '/CoreSelfUpdateAdmissionWordPressFunctions.php';
		require_once self::$source_root . '/tests/Support/WPError.php';
	}

	#[Before]
	protected function set_up_admission_fixture(): void {
		self::load_shims();
	}

	#[After]
	protected function tear_down_admission_fixture(): void {
		if ( is_string( $this->installed_file ) && is_file( $this->installed_file ) ) {
			unlink( $this->installed_file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test owns this exact temporary copied source file.
			foreach ( array( dirname( $this->installed_file ), WP_PLUGIN_DIR ) as $directory ) {
				rmdir( $directory ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Test owns these exact otherwise-empty temporary plugin directories.
			}
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_queued_target_that_fails_at_the_real_activation_boundary_is_fenced(): void {
		$target = $this->queued_target();
		$this->install_actual_fallback( $target );
		$this->assert_fenced( self::CORE_IDENTIFIER );

		$this->set_wp_version( 'not-a-wordpress-version' );
		$this->invoke_lifecycle();

		self::assertFalse( $target->status()->active );
		self::assertSame( 'github_updater_runtime_environment_invalid', $target->status()->failure_code );
		$this->assert_fenced( self::CORE_IDENTIFIER );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_active_target_admits_valid_descriptors_preserves_foreign_values_and_fences_after_broker_loss(): void {
		$target = $this->queued_target();
		$this->install_actual_fallback( $target );

		$this->set_wp_version( '7.0.0' );
		$this->invoke_lifecycle();
		self::assertTrue( $target->status()->active );
		$this->assert_passes_through( self::CORE_IDENTIFIER );

		// Descriptor admission requires discovery policy, exact repository identity, and lowercase 64-hex SHA-256 digest.
		$admitted         = $this->extract_descriptor_admission_callback( true );
		$denied           = $this->extract_descriptor_admission_callback( false );
		$sha256           = str_repeat( 'a', 64 );
		$valid_descriptor = \RAN\WPReleaseUpdater\V1\Contract\IdentityDescriptor::create(
			array(
				'artifact_filename'          => 'ran-booster-1.0.0-beta.51.zip',
				'artifact_identity'          => '101',
				'artifact_sha256'            => $sha256,
				'artifact_size'              => 1024,
				'assurance_facts'            => array(
					'exact_artifact_identity'       => true,
					'exact_commit_identity'         => true,
					'exact_reacquisition_supported' => true,
					'exact_release_identity'        => true,
					'provenance_verified'           => false,
					'publication_immutable'         => false,
					'repository_identity_stable'    => true,
					'trusted_digest_source'         => true,
				),
				'canonical_update_uri'       => 'https://github.com/RocketsAreNostalgic/ran-booster',
				'channel'                    => 'prerelease',
				'commit_identity'            => str_repeat( 'b', 40 ),
				'installed_package_identity' => 'ran-booster/ran-booster.php',
				'prerelease'                 => true,
				'provider_code'              => 'github',
				'release_identity'           => '202',
				'repository_identity'        => '1319710173',
				'repository_locator'         => 'RocketsAreNostalgic/ran-booster',
				'tag'                        => 'v1.0.0-beta.51',
				'target_type'                => 'plugin',
				'version'                    => '1.0.0-beta.51',
			)
		);

		self::assertTrue( $admitted( $valid_descriptor ) );
		self::assertFalse( $denied( $valid_descriptor ) );

		$wrong_repo_descriptor = \RAN\WPReleaseUpdater\V1\Contract\IdentityDescriptor::create(
			array_merge(
				array_diff_key( $valid_descriptor->to_array(), array( 'fingerprint' => true ) ),
				array( 'repository_identity' => '9999999999' )
			)
		);
		self::assertFalse( $admitted( $wrong_repo_descriptor ) );

		$descriptor_from_array = static function ( array $facts ): object {
			return new class( $facts ) {
				/** @param array<string, mixed> $facts */
				public function __construct( private readonly array $facts ) {
				}

				/** @return array<string, mixed> */
				public function to_array(): array {
					return $this->facts;
				}
			};
		};

		$descriptor_with = static fn ( string $repo, string $digest ): object => $descriptor_from_array(
			array(
				'repository_identity' => $repo,
				'artifact_sha256'     => $digest,
			)
		);

		self::assertTrue( $admitted( $descriptor_with( self::CORE_REPO_ID, $sha256 ) ) );

		$invalid_candidates = array(
			'null descriptor'              => null,
			'non-object descriptor'        => 'not-an-object',
			'missing to_array method'      => new \stdClass(),
			'throwing to_array method'     => new class() {
				public function to_array(): never {
					throw new \RuntimeException( 'broken descriptor' );
				}
			},
			'non-array to_array result'    => new class() {
				public function to_array(): string {
					return 'not-an-array';
				}
			},
			'missing repository_identity'  => $descriptor_from_array( array( 'artifact_sha256' => $sha256 ) ),
			'padded repository_identity'   => $descriptor_with( self::CORE_REPO_ID . ' ', $sha256 ),
			'empty artifact_sha256'        => $descriptor_with( self::CORE_REPO_ID, '' ),
			'uppercase artifact_sha256'    => $descriptor_with( self::CORE_REPO_ID, str_repeat( 'A', 64 ) ),
			'prefixed artifact_sha256'     => $descriptor_with( self::CORE_REPO_ID, 'sha256:' . $sha256 ),
			'short 63-hex artifact_sha256' => $descriptor_with( self::CORE_REPO_ID, str_repeat( 'a', 63 ) ),
		);
		foreach ( $invalid_candidates as $label => $candidate ) {
			self::assertFalse( $admitted( $candidate ), $label );
		}

		// Simulate the public runtime losing its request-local broker ownership after activation.
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound,WordPress.WP.GlobalVariablesOverride.Prohibited -- Simulate the public runtime losing its request-local broker ownership after activation.
		$GLOBALS['ran_wp_release_updater_v1_broker_p16'] = new \stdClass();
		self::assertFalse( $target->status()->active );
		$this->assert_fenced( self::CORE_IDENTIFIER );
	}

	private function set_wp_version( string $version ): void {
		global $wp_version;
		$wp_version = $version; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Controlled WordPress version fixture for the isolated lifecycle check.
	}

	private function source_contents(): string {
		$source = file_get_contents( $this->source_file() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Extract bounded production admission/fallback blocks from ran-booster.php.
		self::assertIsString( $source );

		return $source;
	}

	private function extract_descriptor_admission_callback( bool $allows_discovery ): \Closure {
		$source = $this->source_contents();
		$offset = strpos( $source, '->with_descriptor_admission(' );
		self::assertIsInt( $offset, 'ran-booster.php must configure with_descriptor_admission().' );
		$callback_start = strpos( $source, 'static function', $offset );
		self::assertIsInt( $callback_start, 'with_descriptor_admission() must supply a static callback.' );
		$callback_source = $this->balanced_block( $source, $callback_start );
		$policy_stub     = new class( $allows_discovery ) {
			public function __construct( private readonly bool $allows ) {
			}

			public function allows_native_discovery(): bool {
				return $this->allows;
			}
		};
		$core_policy     = static fn (): object => $policy_stub;

		$callback = eval( 'return ' . $callback_source . ';' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- Test executes the exact bounded production admission callback rather than duplicating it.
		self::assertInstanceOf( \Closure::class, $callback );

		return $callback;
	}

	private function queued_target(): CoreSelfUpdateNativeTarget {
		$this->set_wp_version( '7.0.0' );
		$registrar = ReleaseUpdaterBootstrap::register();
		$updater   = ( new ManagedReleaseUpdaterRegistrar( $registrar ) )->plugin(
			$this->installed_core_file(),
			'RocketsAreNostalgic/ran-booster',
			'1319710173',
			'github',
			'prerelease',
			'manual'
		);
		$target    = new CoreSelfUpdateNativeTarget( $updater );

		self::assertTrue( $target->register() );
		self::assertFalse( $target->status()->active );

		return $target;
	}

	private function invoke_lifecycle(): void {
		$callbacks = $GLOBALS['ran_booster_queued_admission_hooks']['after_setup_theme'] ?? array();
		self::assertCount( 1, $callbacks );
		$callbacks[0]['callback']();
	}

	private function install_actual_fallback( CoreSelfUpdateNativeTarget $target ): void {
		$source = $this->source_contents();
		$offset = strpos( $source, "if ( function_exists( 'add_filter' ) ) {" );
		self::assertIsInt( $offset, 'The candidate must provide unconditional Core admission filters.' );
		$block = $this->balanced_block( $source, $offset );

		$core_release_target = $target;
		eval( $block ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- Test executes the exact bounded production fallback block rather than reimplementing it.
	}

	private function assert_fenced( string $identifier ): void {
		$offer    = (object) array(
			'response' => array(
				$identifier               => (object) array( 'plugin' => $identifier ),
				'unrelated/unrelated.php' => (object) array( 'plugin' => 'unrelated/unrelated.php' ),
			),
		);
		$filtered = $this->fallback_filter( 'site_transient_update_plugins', $offer );
		self::assertSame( $offer, $filtered );
		self::assertArrayNotHasKey( $identifier, $filtered->response );
		self::assertArrayHasKey( 'unrelated/unrelated.php', $filtered->response );

		$sentinel = new \stdClass();
		foreach ( array(
			'single plugin target' => array( 'plugin' => $identifier ),
			'bulk plugin targets'  => array( 'plugins' => array( $identifier, 'unrelated/unrelated.php' ) ),
		) as $label => $target ) {
			$extra    = array_merge(
				array(
					'action' => 'update',
					'type'   => 'plugin',
				),
				$target
			);
			$download = $this->fallback_filter( 'upgrader_pre_download', $sentinel, 'https://example.test/core.zip', new \stdClass(), $extra );
			$install  = $this->fallback_filter( 'upgrader_pre_install', $sentinel, $extra );
			self::assertInstanceOf( \WP_Error::class, $download, $label );
			self::assertInstanceOf( \WP_Error::class, $install, $label );
			self::assertSame( 'ran_booster_native_update_core_registration_unavailable', $download->get_error_code(), $label );
			self::assertSame( 'ran_booster_native_update_core_registration_unavailable', $install->get_error_code(), $label );
		}
		foreach ( array(
			'unrelated plugin update' => array(
				'action' => 'update',
				'type'   => 'plugin',
				'plugin' => 'unrelated/unrelated.php',
			),
			'unrelated theme update'  => array(
				'action' => 'update',
				'type'   => 'theme',
				'theme'  => 'unrelated-theme',
			),
			'install-plugin action'   => array(
				'action' => 'install-plugin',
				'type'   => 'plugin',
				'plugin' => $identifier,
			),
		) as $label => $extra ) {
			self::assertSame( $sentinel, $this->fallback_filter( 'upgrader_pre_download', $sentinel, 'https://example.test/unrelated.zip', new \stdClass(), $extra ), $label );
			self::assertSame( $sentinel, $this->fallback_filter( 'upgrader_pre_install', $sentinel, $extra ), $label );
		}
	}

	private function assert_passes_through( string $identifier ): void {
		$offer = (object) array(
			'response' => array(
				$identifier => (object) array( 'plugin' => $identifier ),
			),
		);
		self::assertSame( $offer, $this->fallback_filter( 'site_transient_update_plugins', $offer ) );
		$sentinel = new \stdClass();
		$extra    = array(
			'action' => 'update',
			'type'   => 'plugin',
			'plugin' => $identifier,
		);
		self::assertSame( $sentinel, $this->fallback_filter( 'upgrader_pre_download', $sentinel, 'https://example.test/core.zip', new \stdClass(), $extra ) );
		self::assertSame( $sentinel, $this->fallback_filter( 'upgrader_pre_install', $sentinel, $extra ) );
	}

	private function source_file(): string {
		$source = getenv( 'RAN_BOOSTER_QUEUED_ADMISSION_SOURCE' );
		$source = is_string( $source ) && '' !== $source ? $source : self::$source_root . '/ran-booster.php';
		self::assertFileExists( $source );

		return $source;
	}

	private function installed_core_file(): string {
		if ( is_string( $this->installed_file ) ) {
			return $this->installed_file;
		}
		$directory = WP_PLUGIN_DIR . '/ran-booster';
		self::assertTrue( is_dir( $directory ) || mkdir( $directory, 0700, true ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create only the bounded private test plugin fixture.
		$file = $directory . '/ran-booster.php';
		self::assertTrue( copy( $this->source_file(), $file ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.copy_copy -- Real updater requires a regular installed plugin file in the owned temporary fixture.
		self::assertTrue( chmod( $file, 0600 ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Test fixture keeps its copied plugin source private.
		$this->installed_file = $file;

		return $file;
	}

	private function fallback_filter( string $hook, mixed $value, mixed ...$arguments ): mixed {
		$callbacks = $GLOBALS['ran_booster_queued_admission_hooks'][ $hook ] ?? array();
		$priority  = 'site_transient_update_plugins' === $hook ? PHP_INT_MAX : PHP_INT_MIN;
		$callbacks = array_values( array_filter( $callbacks, static fn ( array $entry ): bool => $priority === $entry['priority'] ) );
		self::assertCount( 1, $callbacks, 'The actual Core fallback must register one callback at its fail-closed priority.' );
		$entry = $callbacks[0];
		$value = $entry['callback']( $value, ...array_slice( $arguments, 0, $entry['accepted_args'] - 1 ) );

		return $value;
	}

	private function balanced_block( string $source, int $offset ): string {
		$tokens = token_get_all( '<?php ' . substr( $source, $offset ) );
		$block  = '';
		$depth  = 0;
		$opened = false;
		foreach ( $tokens as $token ) {
			$text   = is_array( $token ) ? $token[1] : $token;
			$block .= $text;
			if ( '{' === $text ) {
				$opened = true;
				++$depth;
			} elseif ( $opened && '}' === $text && 0 === --$depth ) {
				return ltrim( substr( $block, strlen( '<?php ' ) ) );
			}
		}

		self::fail( 'The candidate Core admission block is unbalanced.' );
	}
}
