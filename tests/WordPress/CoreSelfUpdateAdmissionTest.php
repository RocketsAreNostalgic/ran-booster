<?php
/**
 * Activation-boundary fencing, descriptor-admission, and broker-loss proofs for Core self-updates.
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
use RAN\WPReleaseUpdater\V1\Contract\IdentityDescriptor;
use RAN\WPReleaseUpdater\V1\Runtime\RequestProtocolValidator;
use RAN\WPReleaseUpdater\V1\Runtime\SelectedRuntimeState;

/** Exercises the real public release-updater lifecycle and extracted ran-booster.php admission guards in one isolated subprocess. */
final class CoreSelfUpdateAdmissionTest extends TestCase {

	private const string CORE_IDENTIFIER = 'ran-booster/ran-booster.php';
	private const string CORE_REPO_ID    = '1319710173';

	private string $source_root      = '';
	private ?string $installed_file  = null;
	private ?string $source_contents = null;

	#[Before]
	protected function set_up_admission_fixture(): void {
		$root = getenv( 'RAN_BOOSTER_QUEUED_ADMISSION_ROOT' );
		$root = is_string( $root ) && '' !== $root ? $root : dirname( __DIR__, 2 );
		if ( ! is_dir( $root ) || ! is_file( $root . '/ran-booster.php' ) ) {
			throw new \RuntimeException( 'The queued-admission test source root is unavailable.' );
		}
		$this->source_root = $root;
		$fixture_prefix    = sys_get_temp_dir() . '/ran-booster-queued-admission-';
		if ( defined( 'WP_PLUGIN_DIR' ) && str_starts_with( WP_PLUGIN_DIR, $fixture_prefix ) ) {
			$GLOBALS['ran_booster_queued_admission_fixture_root'] = WP_PLUGIN_DIR;
		} elseif ( ! is_string( $GLOBALS['ran_booster_queued_admission_fixture_root'] ?? null ) ) {
			$GLOBALS['ran_booster_queued_admission_fixture_root'] = $fixture_prefix . bin2hex( random_bytes( 16 ) );
		}

		require_once __DIR__ . '/CoreSelfUpdateAdmissionWordPressFunctions.php';
		require_once $this->source_root . '/tests/Support/WPError.php';
	}

	#[After]
	protected function tear_down_admission_fixture(): void {
		if ( null === $this->installed_file ) {
			return;
		}
		$file                 = $this->installed_file;
		$this->installed_file = null;
		if ( is_file( $file ) && ! is_link( $file ) ) {
			self::assertTrue( unlink( $file ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test owns this exact temporary copied source file.
		}
		foreach ( array( dirname( $file ), WP_PLUGIN_DIR ) as $directory ) {
			if ( is_dir( $directory ) && ! is_link( $directory ) ) {
				self::assertTrue( rmdir( $directory ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Test owns these exact otherwise-empty temporary plugin directories.
			}
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_core_self_update_activation_failure_active_admission_and_broker_loss_boundaries(): void {
		// Phase 1: Queued target that fails at the real activation boundary remains fenced.
		$failed_target = $this->queued_target_with_fallback();
		$this->assert_fenced();

		$this->invoke_lifecycle( 'not-a-wordpress-version' );
		self::assertFalse( $failed_target->status()->active );
		self::assertSame( 'github_updater_runtime_environment_invalid', $failed_target->status()->failure_code );
		$this->assert_fenced();

		// Phase 1 failed before runtime election; clearing broker/hook globals restores a clean pre-activation boundary for Phase 2.
		self::assertFalse( class_exists( RequestProtocolValidator::class, false ) );
		self::assertFalse( class_exists( SelectedRuntimeState::class, false ) );
		unset( $GLOBALS['ran_wp_release_updater_v1_broker_p16'], $GLOBALS['ran_wp_release_updater_conflict_health_registered'] );
		$GLOBALS['ran_booster_queued_admission_hooks'] = array();

		// Phase 2: Active target preserves foreign values, enforces descriptor admission, and fences after live broker loss.
		$active_target = $this->queued_target_with_fallback();
		$this->invoke_lifecycle( '7.0.0' );
		self::assertTrue( $active_target->status()->active );
		$this->assert_passes_through();
		$this->assert_descriptor_admission();

		// Simulate the public runtime losing its request-local broker ownership after activation.
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound,WordPress.WP.GlobalVariablesOverride.Prohibited -- Simulate the public runtime losing its request-local broker ownership after activation.
		$GLOBALS['ran_wp_release_updater_v1_broker_p16'] = new \stdClass();
		self::assertFalse( $active_target->status()->active );
		$this->assert_fenced();
	}

	private function assert_descriptor_admission(): void {
		$callback_source  = $this->extract_production_block( '->with_descriptor_admission(', 'static function' );
		$admitted         = $this->descriptor_admission_callback( $callback_source, true );
		$denied           = $this->descriptor_admission_callback( $callback_source, false );
		$sha256           = str_repeat( 'a', 64 );
		$valid_descriptor = IdentityDescriptor::create(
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
				'installed_package_identity' => self::CORE_IDENTIFIER,
				'prerelease'                 => true,
				'provider_code'              => 'github',
				'release_identity'           => '202',
				'repository_identity'        => self::CORE_REPO_ID,
				'repository_locator'         => 'RocketsAreNostalgic/ran-booster',
				'tag'                        => 'v1.0.0-beta.51',
				'target_type'                => 'plugin',
				'version'                    => '1.0.0-beta.51',
			)
		);

		self::assertTrue( $admitted( $valid_descriptor ) );
		self::assertFalse( $denied( $valid_descriptor ) );

		$wrong_repo_descriptor = IdentityDescriptor::create(
			array_merge(
				array_diff_key( $valid_descriptor->to_array(), array( 'fingerprint' => true ) ),
				array( 'repository_identity' => '9999999999' )
			)
		);
		self::assertFalse( $admitted( $wrong_repo_descriptor ) );

		$descriptor_from_array = static function ( array $facts ): object {
			return new class( $facts ) {
				/** @param array<string, mixed> $facts */
				public function __construct( private readonly array $facts ) {}
				/** @return array<string, mixed> */
				public function to_array(): array {
					return $this->facts;
				}
			};
		};
		$descriptor_with       = static fn ( string $digest, string $repo = self::CORE_REPO_ID ): object => $descriptor_from_array(
			array(
				'repository_identity' => $repo,
				'artifact_sha256'     => $digest,
			)
		);

		self::assertTrue( $admitted( $descriptor_with( $sha256 ) ) );

		foreach ( array(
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
			'padded repository_identity'   => $descriptor_with( $sha256, self::CORE_REPO_ID . ' ' ),
			'empty artifact_sha256'        => $descriptor_with( '' ),
			'uppercase artifact_sha256'    => $descriptor_with( str_repeat( 'A', 64 ) ),
			'prefixed artifact_sha256'     => $descriptor_with( 'sha256:' . $sha256 ),
			'short 63-hex artifact_sha256' => $descriptor_with( str_repeat( 'a', 63 ) ),
		) as $label => $candidate ) {
			self::assertFalse( $admitted( $candidate ), $label );
		}
	}

	private function set_wp_version( string $version ): void {
		global $wp_version;
		$wp_version = $version; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Controlled WordPress version fixture for the isolated lifecycle check.
	}

	private function extract_production_block( string $anchor, ?string $start_token = null ): string {
		if ( null === $this->source_contents ) {
			$source = file_get_contents( $this->source_file() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Extract bounded production admission/fallback blocks from ran-booster.php.
			self::assertIsString( $source );
			$this->source_contents = $source;
		}
		$offset = strpos( $this->source_contents, $anchor );
		self::assertIsInt( $offset, sprintf( 'ran-booster.php must contain %s.', $anchor ) );
		if ( null !== $start_token ) {
			$offset = strpos( $this->source_contents, $start_token, $offset );
			self::assertIsInt( $offset, sprintf( 'ran-booster.php must contain %s after %s.', $start_token, $anchor ) );
		}

		return $this->balanced_block( $this->source_contents, $offset );
	}

	private function eval_production_block( string $code, CoreSelfUpdateNativeTarget|\Closure $binding ): mixed {
		$core_release_target = $binding instanceof CoreSelfUpdateNativeTarget ? $binding : null;
		$core_policy         = $binding instanceof \Closure ? $binding : null;

		return eval( $code ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- Test executes exact bounded production admission/fallback blocks from ran-booster.php rather than reimplementing them.
	}

	private function descriptor_admission_callback( string $callback_source, bool $allows_discovery ): \Closure {
		$policy_stub = new class( $allows_discovery ) {
			public function __construct( private readonly bool $allows ) {}
			public function allows_native_discovery(): bool {
				return $this->allows;
			}
		};
		$callback    = $this->eval_production_block( 'return ' . $callback_source . ';', static fn (): object => $policy_stub );
		self::assertInstanceOf( \Closure::class, $callback );

		return $callback;
	}

	private function queued_target_with_fallback(): CoreSelfUpdateNativeTarget {
		$this->set_wp_version( '7.0.0' );
		$registrar = ReleaseUpdaterBootstrap::register();
		$updater   = ( new ManagedReleaseUpdaterRegistrar( $registrar ) )->plugin(
			$this->installed_core_file(),
			'RocketsAreNostalgic/ran-booster',
			self::CORE_REPO_ID,
			'github',
			'prerelease',
			'manual'
		);
		$target    = new CoreSelfUpdateNativeTarget( $updater );

		self::assertTrue( $target->register() );
		self::assertFalse( $target->status()->active );
		$this->eval_production_block( $this->extract_production_block( "if ( function_exists( 'add_filter' ) ) {" ), $target );

		return $target;
	}

	private function invoke_lifecycle( string $wp_version ): void {
		$this->set_wp_version( $wp_version );
		$callbacks = $GLOBALS['ran_booster_queued_admission_hooks']['after_setup_theme'] ?? array();
		self::assertCount( 1, $callbacks );
		$callbacks[0]['callback']();
	}

	private function assert_fenced(): void {
		$offer    = (object) array(
			'response' => array(
				self::CORE_IDENTIFIER     => (object) array( 'plugin' => self::CORE_IDENTIFIER ),
				'unrelated/unrelated.php' => (object) array( 'plugin' => 'unrelated/unrelated.php' ),
			),
		);
		$filtered = $this->fallback_filter( 'site_transient_update_plugins', $offer );
		self::assertSame( $offer, $filtered );
		self::assertArrayNotHasKey( self::CORE_IDENTIFIER, $filtered->response );
		self::assertArrayHasKey( 'unrelated/unrelated.php', $filtered->response );

		$sentinel   = new \stdClass();
		$hook_extra = static fn ( string $key, string|array $target, string $action = 'update', string $type = 'plugin' ): array => array(
			'action' => $action,
			'type'   => $type,
			$key     => $target,
		);
		foreach ( array(
			'single plugin target' => $hook_extra( 'plugin', self::CORE_IDENTIFIER ),
			'bulk plugin targets'  => $hook_extra( 'plugins', array( self::CORE_IDENTIFIER, 'unrelated/unrelated.php' ) ),
		) as $label => $extra ) {
			$download = $this->fallback_filter( 'upgrader_pre_download', $sentinel, 'https://example.test/core.zip', new \stdClass(), $extra );
			$install  = $this->fallback_filter( 'upgrader_pre_install', $sentinel, $extra );
			self::assertInstanceOf( \WP_Error::class, $download, $label );
			self::assertInstanceOf( \WP_Error::class, $install, $label );
			self::assertSame( 'ran_booster_native_update_core_registration_unavailable', $download->get_error_code(), $label );
			self::assertSame( 'ran_booster_native_update_core_registration_unavailable', $install->get_error_code(), $label );
		}
		foreach ( array(
			'unrelated plugin update' => $hook_extra( 'plugin', 'unrelated/unrelated.php' ),
			'unrelated theme update'  => $hook_extra( 'theme', 'unrelated-theme', 'update', 'theme' ),
			'install-plugin action'   => $hook_extra( 'plugin', self::CORE_IDENTIFIER, 'install-plugin' ),
		) as $label => $extra ) {
			self::assertSame( $sentinel, $this->fallback_filter( 'upgrader_pre_download', $sentinel, 'https://example.test/unrelated.zip', new \stdClass(), $extra ), $label );
			self::assertSame( $sentinel, $this->fallback_filter( 'upgrader_pre_install', $sentinel, $extra ), $label );
		}
	}

	private function assert_passes_through(): void {
		$offer = (object) array(
			'response' => array(
				self::CORE_IDENTIFIER => (object) array( 'plugin' => self::CORE_IDENTIFIER ),
			),
		);
		self::assertSame( $offer, $this->fallback_filter( 'site_transient_update_plugins', $offer ) );
		self::assertArrayHasKey( self::CORE_IDENTIFIER, $offer->response );
		$sentinel = new \stdClass();
		$extra    = array(
			'action' => 'update',
			'type'   => 'plugin',
			'plugin' => self::CORE_IDENTIFIER,
		);
		self::assertSame( $sentinel, $this->fallback_filter( 'upgrader_pre_download', $sentinel, 'https://example.test/core.zip', new \stdClass(), $extra ) );
		self::assertSame( $sentinel, $this->fallback_filter( 'upgrader_pre_install', $sentinel, $extra ) );
	}

	private function source_file(): string {
		$source = getenv( 'RAN_BOOSTER_QUEUED_ADMISSION_SOURCE' );
		$source = is_string( $source ) && '' !== $source ? $source : $this->source_root . '/ran-booster.php';
		self::assertFileExists( $source );

		return $source;
	}

	private function installed_core_file(): string {
		if ( is_string( $this->installed_file ) ) {
			return $this->installed_file;
		}
		$directory = WP_PLUGIN_DIR . '/ran-booster';
		self::assertTrue( is_dir( $directory ) || mkdir( $directory, 0700, true ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create only the bounded private test plugin fixture.
		$file                 = $directory . '/ran-booster.php';
		$this->installed_file = $file;
		self::assertTrue( copy( $this->source_file(), $file ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.copy_copy -- Real updater requires a regular installed plugin file in the owned temporary fixture.
		self::assertTrue( chmod( $file, 0600 ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Test fixture keeps its copied plugin source private.

		return $file;
	}

	private function fallback_filter( string $hook, mixed $value, mixed ...$arguments ): mixed {
		$callbacks = $GLOBALS['ran_booster_queued_admission_hooks'][ $hook ] ?? array();
		$priority  = 'site_transient_update_plugins' === $hook ? PHP_INT_MAX : PHP_INT_MIN;
		$callbacks = array_values( array_filter( $callbacks, static fn ( array $entry ): bool => $priority === $entry['priority'] ) );
		self::assertCount( 1, $callbacks, 'The actual Core fallback must register one callback at its fail-closed priority.' );
		$entry = $callbacks[0];

		return $entry['callback']( $value, ...array_slice( $arguments, 0, $entry['accepted_args'] - 1 ) );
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
