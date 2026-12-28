<?php
/**
 * Unit tests for ExtensionUpdates registration, descriptor admission, offer suppression, notice scoping, and logging.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\WordPress;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\Admin\BoosterNoticeScope;
use RAN\Admin\ExtensionsController;
use RAN\Tests\Support\CapturesBoosterLog;
use RAN\WordPress\ExtensionUpdates;
use RAN\WordPress\ManagedReleaseUpdaterRegistrar;
use RAN\WPReleaseUpdater\V1\Contract\IdentityDescriptor;

final class ExtensionUpdatesTest extends TestCase {
	use CapturesBoosterLog;

	private bool $fail_ownership_read = false;

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_registration_and_descriptor_admission_enforce_limits_and_live_catalogue(): void {
		define( 'RAN_BOOSTER_MAX_DOWNLOAD_BYTES', 2097152 );
		if ( ! defined( 'WP_PLUGIN_DIR' ) ) {
			define( 'WP_PLUGIN_DIR', '/tmp/wp-plugins' );
		}

		// 1. Compatible active and inactive catalogue extensions register through one path and enforce descriptor admission.
		$runtime                   = $this->recording_runtime();
		$this->fail_ownership_read = false;
		$ownership_throws          = 0;
		$this->updates(
			$runtime,
			function ( string $plugin ) use ( &$ownership_throws ): bool {
				unset( $plugin );
				if ( $this->fail_ownership_read ) {
					++$ownership_throws;
					throw new \RuntimeException( 'Synthetic ownership read failure.' );
				}
				return false;
			},
			fn (): array => array( $this->extension( 'Active' ), $this->extension( 'Installed, inactive' ) )
		)->register();

		self::assertCount( 2, $runtime->plugins );
		self::assertSame( array(), $runtime->guards );
		self::assertSame( 'manual', $runtime->plugins[0][5] );
		self::assertSame( 'manual', $runtime->plugins[1][5] );
		self::assertSame( 2097152, $runtime->plugins[0][7] );
		self::assertSame( 2097152, $runtime->plugins[1][7] );
		self::assertTrue( ( $runtime->admissions[0] )( $this->descriptor() ) );
		self::assertFalse( ( $runtime->admissions[0] )( $this->descriptor( version: '1.2.3-beta.2' ) ) );
		self::assertFalse( ( $runtime->admissions[0] )( $this->descriptor( digest: str_repeat( 'b', 64 ) ) ) );
		$this->fail_ownership_read = true;
		self::assertFalse( ( $runtime->admissions[0] )( $this->descriptor() ) );
		self::assertSame( 1, $ownership_throws );

		// 2. Descriptor admission rechecks the live catalogue entry rather than trusting registration-time compatibility.
		$recheck_runtime = $this->recording_runtime();
		$calls           = 0;
		$this->updates(
			$recheck_runtime,
			self::unmanaged( ... ),
			function () use ( &$calls ): array {
				++$calls;
				return array( $this->extension( 'Active', array( 'compatible' => 1 === $calls ) ) );
			}
		)->register();

		self::assertCount( 1, $recheck_runtime->plugins );
		self::assertSame( array(), $recheck_runtime->guards );
		self::assertFalse( ( $recheck_runtime->admissions[0] )( $this->descriptor() ) );
		self::assertSame( 2, $calls );

		// 3. Offer suppression remains safe without WordPress hook functions loaded.
		self::assertFalse( function_exists( 'add_filter' ) );
		$headless_checks = 0;
		$this->updates(
			new \stdClass(),
			static function ( string $plugin ) use ( &$headless_checks ): bool {
				unset( $plugin );
				++$headless_checks;
				return false;
			},
			fn (): array => array( $this->extension( 'Active' ) )
		)->register();
		self::assertSame( 1, $headless_checks );
	}

	public function test_does_not_register_a_compatible_catalogue_extension_with_existing_management(): void {
		$runtime = $this->recording_runtime();
		$checked = array();
		$this->updates(
			$runtime,
			static function ( string $plugin ) use ( &$checked ): bool {
				$checked[] = $plugin;
				return true;
			},
			fn (): array => array( $this->extension( 'Installed, inactive' ) )
		)->register();

		self::assertSame( array( 'example/example.php' ), $checked );
		self::assertSame( array(), $runtime->plugins );
		self::assertSame( array(), $runtime->admissions );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_offer_suppression_operation_guard_unavailable_registrar_and_secret_free_logging(): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		$offer   = (object) array( 'new_version' => '1.2.4' );
		$sibling = array( 'other/other.php' => $offer );

		// 1. Shared hook stubs leave uninitialized observer globals untouched.
		$observers = array(
			'ran_booster_external_fixture_addon_actions',
			'ran_booster_external_fixture_actions',
			'ran_booster_get_test_actions',
			'ran_booster_extension_update_actions',
			'ran_booster_extension_update_filters',
			'ran_booster_runtime_actions',
		);
		foreach ( $observers as $key ) {
			unset( $GLOBALS[ $key ] );
		}
		$callback = static function (): void {};
		$filter   = static fn ( mixed $value ): mixed => $value;
		\add_action( 'admin_notices', $callback );
		\add_filter( 'site_transient_update_plugins', $filter, 20, 1 );
		foreach ( $observers as $key ) {
			self::assertArrayNotHasKey( $key, $GLOBALS, "Unopted observer global {$key} must stay absent." );
		}
		$GLOBALS['ran_booster_extension_update_actions'] = array();
		\add_action( 'admin_notices', $callback );
		self::assertSame( array( $callback ), $GLOBALS['ran_booster_extension_update_actions']['admin_notices'] );
		foreach ( array_diff( $observers, array( 'ran_booster_extension_update_actions' ) ) as $key ) {
			self::assertArrayNotHasKey( $key, $GLOBALS, "Unrelated observer global {$key} must stay absent." );
		}
		unset( $GLOBALS['ran_booster_extension_update_actions'] );

		// 2. Ineligible ownership is checked lazily only for matching offers.
		$GLOBALS['ran_booster_extension_update_filters'] = array();
		$entries = array();
		foreach ( array( 'managed', 'unmanaged', 'unknown', 'absent' ) as $slug ) {
			$entries[] = $this->extension(
				'absent' === $slug ? 'Not installed' : 'Active',
				array(
					'plugin'     => "$slug/$slug.php",
					'compatible' => 'absent' === $slug,
				)
			);
		}
		$checked = array();
		$this->updates(
			new \stdClass(),
			static function ( string $plugin ) use ( &$checked ): bool {
				$checked[] = $plugin;
				if ( 'unknown/unknown.php' === $plugin ) {
					throw new \RuntimeException( 'Synthetic ownership read failure.' );
				}
				return 'managed/managed.php' === $plugin;
			},
			static fn (): array => $entries
		)->register();

		self::assertSame( array(), $checked );
		self::assertArrayNotHasKey( 'ran_booster_extension_update_actions', $GLOBALS );
		self::assertSame( array(), $this->read_offers( array() ) );
		self::assertSame( $sibling, $this->read_offers( $sibling ) );
		self::assertSame( array(), $checked );
		$plugin_ids = array_column( $entries, 'plugin' );
		self::assertSame(
			$sibling + array( 'managed/managed.php' => $offer ),
			$this->read_offers( $sibling + array_fill_keys( $plugin_ids, $offer ) )
		);
		self::assertSame( $plugin_ids, $checked );

		// 3. Eligible ownership read failure blocks registration and suppresses only its offer without rechecking.
		$GLOBALS['ran_booster_extension_update_filters'] = array();
		$failed_checks                                   = array();
		$this->updates(
			new \stdClass(),
			static function ( string $plugin ) use ( &$failed_checks ): bool {
				$failed_checks[] = $plugin;
				throw new \RuntimeException( 'Synthetic ownership read failure.' );
			},
			fn (): array => array( $this->extension( 'Installed, inactive' ) )
		)->register();

		self::assertSame( array( 'example/example.php' ), $failed_checks );
		self::assertArrayNotHasKey( 'ran_booster_extension_update_actions', $GLOBALS );
		self::assertSame( $sibling, $this->read_offers( $sibling + array( 'example/example.php' => $offer ) ) );
		self::assertSame( array( 'example/example.php' ), $failed_checks );

		// 4. Unavailable registrar stays headless without a callback and invokes a supplied callback once.
		$GLOBALS['ran_booster_extension_update_actions'] = array();
		$GLOBALS['ran_booster_extension_update_filters'] = array();
		$two_extensions                                  = array(
			$this->extension( 'Active' ),
			$this->extension( 'Active', array( 'plugin' => 'second/second.php' ) ),
		);
		$this->updates( new \stdClass(), self::unmanaged( ... ), static fn (): array => $two_extensions )->register();

		self::assertSame( array(), $GLOBALS['ran_booster_extension_update_actions'] );
		self::assertSame( array(), $this->read_offers( array_fill_keys( array( 'example/example.php', 'second/second.php' ), $offer ) ) );
		$notice_calls = 0;
		$this->updates(
			new \stdClass(),
			self::unmanaged( ... ),
			static fn (): array => $two_extensions,
			null,
			static function () use ( &$notice_calls ): void {
				++$notice_calls;
			}
		)->register();
		self::assertSame( 1, $notice_calls );

		// 5. Operation guard is forwarded and short-circuits admission and suppression post-latch.
		if ( ! defined( 'WP_PLUGIN_DIR' ) ) {
			define( 'WP_PLUGIN_DIR', '/tmp/wp-plugins' );
		}
		$GLOBALS['ran_booster_extension_update_filters'] = array();

		$allowed          = true;
		$guard_runtime    = $this->recording_runtime();
		$ineligible       = $this->extension(
			'Active',
			array(
				'plugin'     => 'ineligible/ineligible.php',
				'compatible' => false,
			)
		);
		$ownership_checks = 0;
		$this->updates(
			$guard_runtime,
			static function ( string $plugin ) use ( &$ownership_checks ): bool {
				unset( $plugin );
				++$ownership_checks;
				return false;
			},
			fn (): array => array( $this->extension( 'Active' ), $ineligible ),
			static function () use ( &$allowed ): bool {
				return $allowed;
			}
		)->register();

		self::assertCount( 1, $guard_runtime->guards );
		self::assertIsCallable( $guard_runtime->guards[0] );
		self::assertTrue( ( $guard_runtime->guards[0] )() );
		self::assertCount( 1, $guard_runtime->admissions );
		self::assertIsCallable( $guard_runtime->admissions[0] );

		$allowed = false;
		self::assertFalse( ( $guard_runtime->guards[0] )() );
		self::assertFalse( ( $guard_runtime->admissions[0] )( $this->descriptor() ) );
		self::assertSame( $sibling, $this->read_offers( array( 'ineligible/ineligible.php' => $offer ) + $sibling ) );
		self::assertSame( 1, $ownership_checks, 'Post-latch suppression must drop offers without querying managed package ownership again.' );

		// 6. Throwing register(), admits(), and suppress() callbacks and abnormal boot failures log secret-free diagnostics.
		$GLOBALS['ran_booster_extension_update_filters'] = array();
		$this->start_log_capture();
		try {
			$this->updates(
				new \stdClass(),
				static function ( string $plugin ): bool {
					unset( $plugin );
					throw new \RuntimeException( 'ghp_secret_register_extension_1234567890' );
				},
				fn (): array => array( $this->extension( 'Active' ) )
			)->register();

			$admits_runtime            = $this->recording_runtime();
			$this->fail_ownership_read = false;
			$this->updates(
				$admits_runtime,
				function ( string $plugin ): bool {
					unset( $plugin );
					if ( $this->fail_ownership_read ) {
						throw new \RuntimeException( 'ghp_secret_admits_extension_1234567890' );
					}
					return false;
				},
				fn (): array => array( $this->extension( 'Active' ) )
			)->register();
			$this->fail_ownership_read = true;
			self::assertFalse( ( $admits_runtime->admissions[0] )( $this->descriptor() ) );

			$this->updates(
				new \stdClass(),
				static function ( string $plugin ): bool {
					unset( $plugin );
					throw new \RuntimeException( 'ghp_secret_suppress_extension_1234567890' );
				},
				static fn (): array => array( $ineligible )
			)->register();
			self::assertSame( array(), $this->read_offers( array( 'ineligible/ineligible.php' => $offer ) ) );

			$lines           = $this->captured_log_lines();
			$exception_lines = array_values( array_filter( $lines, static fn ( string $line ): bool => str_contains( $line, '"exception_class":"RuntimeException"' ) ) );
			// Routine eligible ('registered') and ineligible boot calls emit zero log lines.
			self::assertCount( 3, $lines );
			self::assertCount( 3, $exception_lines );
			self::assertStringContainsString( '"operation":"register_extension_updates"', $exception_lines[0] );
			self::assertStringContainsString( '"operation":"admit_extension_update"', $exception_lines[1] );
			self::assertStringContainsString( '"operation":"check_extension_ownership"', $exception_lines[2] );
			self::assertStringContainsString( '"provider":"github"', $exception_lines[2] );
			self::assertStringContainsString( '"package_slug":"ineligible"', $exception_lines[2] );

			// Abnormal boot failures (registrar_unavailable, not_registered) still log.
			$this->updates( new \stdClass(), self::unmanaged( ... ), fn (): array => array( $this->extension( 'Active' ) ) )->register();
			$this->updates( $this->recording_runtime( false ), self::unmanaged( ... ), fn (): array => array( $this->extension( 'Active' ) ) )->register();

			$all_lines = $this->captured_log_lines();
			self::assertCount( 5, $all_lines );
			self::assertStringContainsString( '"outcome_code":"registrar_unavailable"', $all_lines[3] );
			self::assertStringContainsString( '"outcome_code":"not_registered"', $all_lines[4] );
			foreach ( $all_lines as $line ) {
				self::assertStringContainsString( '"step":"extension_updates"', $line );
				self::assertStringNotContainsString( 'ghp_secret_', $line );
			}
		} finally {
			$this->stop_log_capture();
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_dependency_notice_uses_admin_shell_scope_and_translated_submenu_hook(): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		unset( $GLOBALS['ran_booster_test_plugin_page_hookname'] );

		// 1. Default admin shell scope across Booster Extensions, Plugins, Dashboard, and legacy hook IDs.
		foreach ( array( 'booster_page_ran-booster-extensions', 'plugins', 'dashboard', 'ran-booster_page_ran-booster-extensions' ) as $screen_id ) {
			list( $output, $deferred ) = $this->render_unavailable_notice( $screen_id );
			if ( 'booster_page_ran-booster-extensions' === $screen_id ) {
				self::assertSame( '', $output );
				self::assertStringContainsString( 'notice notice-warning inline', $deferred );
				self::assertSame( 1, substr_count( $deferred, 'Native extension updates are unavailable' ) );
				// Booster screens load the static Notice CSS, so the notice is a static Notice there.
				self::assertStringContainsString( 'class="notice notice-warning inline ran-wp-ui-notice ran-wp-ui-box-sizing is-warning"', $deferred );
				self::assertMatchesRegularExpression( '~<div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content><p>[^<]+</p></div><svg class="ran-wp-ui-notice__icon"[^>]*>(?:<path [^>]*></path>)+</svg></div>~', $deferred );
			} elseif ( 'plugins' === $screen_id ) {
				self::assertStringContainsString( 'notice notice-warning', $output );
				self::assertStringNotContainsString( 'notice notice-warning inline', $output );
				// The Plugins screen may not load the static Notice CSS; it renders a native WordPress admin notice.
				self::assertStringNotContainsString( 'ran-wp-ui-notice', $output );
				self::assertStringNotContainsString( 'data-ran-booster-ui-notice', $output );
				self::assertStringContainsString( '<p>Native extension updates are unavailable', $output );
				self::assertSame( '', $deferred );
			} else {
				self::assertSame( '', $output );
				self::assertSame( '', $deferred );
			}
		}

		// 2. Translated Extensions submenu hook prefix switches the Booster shell screen match cleanly.
		$GLOBALS['ran_booster_test_plugin_page_hookname'] = static fn ( string $slug, string $parent_page ): string => 'ran-booster' === $parent_page ? 'propulseur_page_' . $slug : 'admin_page_' . $slug;
		try {
			foreach ( array( 'propulseur_page_ran-booster-extensions', 'booster_page_ran-booster-extensions' ) as $screen_id ) {
				list( $output, $deferred ) = $this->render_unavailable_notice( $screen_id );
				self::assertSame( '', $output );
				if ( 'propulseur_page_ran-booster-extensions' === $screen_id ) {
					self::assertStringContainsString( 'notice notice-warning inline ran-wp-ui-notice', $deferred );
				} else {
					self::assertSame( '', $deferred );
				}
			}
		} finally {
			unset( $GLOBALS['ran_booster_test_plugin_page_hookname'] );
		}
	}

	/**
	 * @param callable(string): bool                 $managed_package_exists
	 * @param callable(): list<array<string, mixed>> $catalogue
	 * @param (callable(): bool)|null                $operation_allowed
	 * @param (callable(): void)|null                $on_unavailable
	 */
	private function updates( object $runtime, callable $managed_package_exists, callable $catalogue, ?callable $operation_allowed = null, ?callable $on_unavailable = null ): ExtensionUpdates {
		return new ExtensionUpdates( new ManagedReleaseUpdaterRegistrar( $runtime ), $managed_package_exists, $catalogue, $operation_allowed, $on_unavailable );
	}

	private static function unmanaged( string $plugin ): bool {
		unset( $plugin );
		return false;
	}

	/** @return array{0: string, 1: string} */
	private function render_unavailable_notice( string $screen_id ): array {
		$GLOBALS['ran_booster_notice_scope_screen']      = (object) array( 'id' => $screen_id );
		$GLOBALS['ran_booster_extension_update_actions'] = array();
		$this->updates( new \stdClass(), self::unmanaged( ... ), fn (): array => array( $this->extension( 'Active' ) ), null, ExtensionsController::register_updates_unavailable_notice( ... ) )->register();
		self::assertIsArray( $GLOBALS['ran_booster_extension_update_actions']['admin_notices'] ?? null );
		$notice = $GLOBALS['ran_booster_extension_update_actions']['admin_notices'][0];
		ob_start();
		$notice();
		$output = (string) ob_get_clean();
		ob_start();
		BoosterNoticeScope::render_shell_notices();
		$deferred = (string) ob_get_clean();
		ob_start();
		BoosterNoticeScope::render_shell_notices();
		self::assertSame( '', (string) ob_get_clean() );

		return array( $output, $deferred );
	}

	/**
	 * @param array<string, object> $offers
	 * @return array<string, object>
	 */
	private function read_offers( array $offers ): array {
		$transient = (object) array( 'response' => $offers );
		foreach ( $GLOBALS['ran_booster_extension_update_filters']['site_transient_update_plugins'][ PHP_INT_MAX ] ?? array() as $filter ) {
			$transient = $filter( $transient );
		}
		return $transient->response;
	}

	/** @return object{plugins: list<array<array-key, mixed>>, admissions: list<callable>, guards: list<callable>} */
	private function recording_runtime( bool $register_result = true ): object {
		return new class( $register_result ) {
			/** @var list<array<array-key, mixed>> */
			public array $plugins = array();
			/** @var list<callable> */
			public array $admissions = array();
			/** @var list<callable> */
			public array $guards = array();

			public function __construct( private bool $register_result ) {}

			public function with_descriptor_admission( callable $admission ): object {
				$this->admissions[] = $admission;

				return new class(
					function ( array $arguments ): void {
						$this->plugins[] = $arguments;
					},
					function ( callable $guard ): void {
						$this->guards[] = $guard;
					},
					$this->register_result
				) {
					/**
					 * @param \Closure(array<array-key, mixed>): void $record_plugin
					 * @param \Closure(callable): void                $record_guard
					 */
					public function __construct( private \Closure $record_plugin, private \Closure $record_guard, private bool $register_result ) {}

					public function with_operation_guard( callable $guard ): object {
						( $this->record_guard )( $guard );
						return clone $this;
					}

					public function plugin( mixed ...$arguments ): object {
						( $this->record_plugin )( $arguments );
						return new class( $this->register_result ) {
							public function __construct( private bool $register_result ) {}

							public function register(): bool {
								return $this->register_result;
							}
						};
					}
				};
			}
		};
	}

	/**
	 * @param array<string, mixed> $overrides
	 * @return array<string, mixed>
	 */
	private function extension( string $state = 'Active', array $overrides = array() ): array {
		return array_replace(
			array(
				'plugin'               => 'example/example.php',
				'release_version'      => '1.2.3-beta.1',
				'asset_sha256'         => str_repeat( 'a', 64 ),
				'repository'           => 'owner/example',
				'repository_id'        => '42',
				'canonical_update_uri' => 'https://github.com/owner/example',
				'compatible'           => true,
				'state'                => $state,
			),
			$overrides
		);
	}

	private function descriptor( string $version = '1.2.3-beta.1', string $digest = '' ): IdentityDescriptor {
		require_once dirname( __DIR__, 2 ) . '/vendor/rocketsarenostalgic/wp-release-updater/runtime.php';
		$digest = '' === $digest ? str_repeat( 'a', 64 ) : $digest;
		return IdentityDescriptor::create(
			array(
				'artifact_filename'          => 'example.zip',
				'artifact_identity'          => 'asset-1',
				'artifact_sha256'            => $digest,
				'artifact_size'              => 100,
				'assurance_facts'            => array_fill_keys( array( 'exact_artifact_identity', 'exact_commit_identity', 'exact_reacquisition_supported', 'exact_release_identity', 'provenance_verified', 'publication_immutable', 'repository_identity_stable', 'trusted_digest_source' ), true ),
				'canonical_update_uri'       => 'https://github.com/owner/example',
				'channel'                    => 'prerelease',
				'commit_identity'            => 'commit-1',
				'installed_package_identity' => 'example/example.php',
				'prerelease'                 => true,
				'provider_code'              => 'github',
				'release_identity'           => 'release-1',
				'repository_identity'        => '42',
				'repository_locator'         => 'owner/example',
				'tag'                        => 'v' . $version,
				'target_type'                => 'plugin',
				'version'                    => $version,
			)
		);
	}
}
