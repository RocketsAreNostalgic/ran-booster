<?php
/**
 * Unit tests for ExtensionUpdates registration, descriptor admission, offer suppression, and logging.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\WordPress;

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use RAN\Logging\BoosterLogger;
use RAN\Logging\TemporaryDebugCapture;
use RAN\WPReleaseUpdater\V1\Contract\IdentityDescriptor;
use RAN\Admin\BoosterNoticeScope;
use RAN\Admin\ExtensionsController;
use RAN\WordPress\ExtensionUpdates;
use RAN\WordPress\ManagedReleaseUpdaterRegistrar;

final class ExtensionUpdatesTest extends TestCase {
	private bool $ownership_read_failed = false;

	#[RunInSeparateProcess]
	public function test_registers_compatible_active_and_inactive_catalogue_extensions_through_one_path(): void {
		define( 'RAN_BOOSTER_MAX_DOWNLOAD_BYTES', 2097152 );
		if ( ! defined( 'WP_PLUGIN_DIR' ) ) {
			define( 'WP_PLUGIN_DIR', '/tmp/wp-plugins' );
		}
		$runtime = new class() {
			/** @var list<array<array-key, mixed>> */
			public array $plugins = array();
			/** @var list<callable> */
			public array $admissions = array();
			public function with_descriptor_admission( callable $admission ): object {
				$this->admissions[] = $admission;
				$plugins            = &$this->plugins;
				return new class( function ( array $arguments ) use ( &$plugins ): void {
					$plugins[] = $arguments;
				} ) {
					public function __construct( private \Closure $record ) {}
					public function plugin( mixed ...$arguments ): object {
						( $this->record )( $arguments );
						return new class() { public function register(): bool {
								return true;
						} };
					}
				};
			}
		};
		$updates = new ExtensionUpdates(
			new ManagedReleaseUpdaterRegistrar( $runtime ),
			function ( string $plugin ): bool {
				unset( $plugin );
				if ( $this->ownership_read_failed ) {
					throw new \RuntimeException( 'Synthetic ownership read failure.' );
				}
				return false;
			},
			fn (): array => array( $this->extension( 'Active' ), $this->extension( 'Installed, inactive' ) )
		);

		$updates->register();

		self::assertCount( 2, $runtime->plugins );
		self::assertSame( 'manual', $runtime->plugins[0][5] );
		self::assertSame( 'manual', $runtime->plugins[1][5] );
		self::assertSame( 2097152, $runtime->plugins[0][7] );
		self::assertSame( 2097152, $runtime->plugins[1][7] );
		self::assertTrue( ( $runtime->admissions[0] )( $this->descriptor() ) );
		self::assertFalse( ( $runtime->admissions[0] )( $this->descriptor( version: '1.2.3-beta.2' ) ) );
		self::assertFalse( ( $runtime->admissions[0] )( $this->descriptor( digest: str_repeat( 'b', 64 ) ) ) );
		$this->ownership_read_failed = true;
		self::assertFalse( ( $runtime->admissions[0] )( $this->descriptor() ) );
	}

	#[RunInSeparateProcess]
	public function test_descriptor_admission_rechecks_the_current_catalogue_entry(): void {
		$runtime = new class() {
			public mixed $admission = null;
			public function with_descriptor_admission( callable $admission ): object {
				$this->admission = $admission;
				return new class() { public function plugin( mixed ...$arguments ): object {
						unset( $arguments );
						return new class() { public function register(): bool {
								return true;
						} };
				} };
			}
		};
		$calls   = 0;
		$updates = new ExtensionUpdates(
			new ManagedReleaseUpdaterRegistrar( $runtime ),
			static fn ( string $plugin ): bool => '' === $plugin && false,
			function () use ( &$calls ): array {
				++$calls;
				$extension               = $this->extension( 'Active' );
				$extension['compatible'] = 1 === $calls;
				return array( $extension );
			}
		);

		$updates->register();

		self::assertFalse( ( $runtime->admission )( $this->descriptor() ) );
	}

	#[RunInSeparateProcess]
	public function test_ineligible_ownership_is_checked_only_for_matching_offers(): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		$GLOBALS['ran_booster_extension_update_filters'] = array();
		$entries = array();
		foreach ( array( 'managed', 'unmanaged', 'unknown', 'absent' ) as $slug ) {
			$extension               = $this->extension( 'absent' === $slug ? 'Not installed' : 'Active' );
			$extension['plugin']     = "$slug/$slug.php";
			$extension['compatible'] = 'absent' === $slug;
			$entries[]               = $extension;
		}
		$checked = array();
		$updates = new ExtensionUpdates(
			new ManagedReleaseUpdaterRegistrar( new \stdClass() ),
			static function ( string $plugin ) use ( &$checked ): bool {
				$checked[] = $plugin;
				if ( 'unknown/unknown.php' === $plugin ) {
					throw new \RuntimeException( 'Synthetic ownership read failure.' );
				}
				return 'managed/managed.php' === $plugin;
			},
			static fn (): array => $entries
		);

		$updates->register();

		self::assertSame( array(), $checked );
		self::assertArrayNotHasKey( 'ran_booster_extension_update_actions', $GLOBALS );
		$offer   = (object) array( 'new_version' => '1.2.4' );
		$sibling = array( 'other/other.php' => $offer );
		self::assertSame( array(), $this->read_offers( array() ) );
		self::assertSame( $sibling, $this->read_offers( $sibling ) );
		self::assertSame( array(), $checked );

		$plugin_ids = array_column( $entries, 'plugin' );
		self::assertSame(
			$sibling + array( 'managed/managed.php' => $offer ),
			$this->read_offers( $sibling + array_fill_keys( $plugin_ids, $offer ) )
		);
		self::assertSame( $plugin_ids, $checked );
	}

	#[RunInSeparateProcess]
	public function test_eligible_ownership_read_failure_blocks_registration_and_only_its_offer(): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		$GLOBALS['ran_booster_extension_update_filters'] = array();
		$checked = array();
		$updates = new ExtensionUpdates(
			new ManagedReleaseUpdaterRegistrar( new \stdClass() ),
			static function ( string $plugin ) use ( &$checked ): bool {
				$checked[] = $plugin;
				throw new \RuntimeException( 'Synthetic ownership read failure.' );
			},
			fn (): array => array( $this->extension( 'Installed, inactive' ) )
		);

		$updates->register();

		self::assertSame( array( 'example/example.php' ), $checked );
		self::assertArrayNotHasKey( 'ran_booster_extension_update_actions', $GLOBALS );
		$offer   = (object) array( 'new_version' => '1.2.4' );
		$sibling = array( 'other/other.php' => $offer );
		self::assertSame( $sibling, $this->read_offers( $sibling + array( 'example/example.php' => $offer ) ) );
		self::assertSame( array( 'example/example.php' ), $checked );
	}

	#[RunInSeparateProcess]
	public function test_throwing_register_admits_and_suppress_callbacks_log_secret_free_diagnostics(): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		if ( ! defined( 'WP_PLUGIN_DIR' ) ) {
			define( 'WP_PLUGIN_DIR', '/tmp/wp-plugins' );
		}
		$GLOBALS['ran_booster_extension_update_filters'] = array();

		$directory = sys_get_temp_dir() . '/ran-extension-updates-' . bin2hex( random_bytes( 8 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated capture fixture.
		self::assertTrue( mkdir( $directory, 0700 ) );
		$capture = new TemporaryDebugCapture( $directory . '/secrets.json' );
		$capture->start();
		BoosterLogger::configure_capture( $capture );
		try {
			// 1. Throwing in register() logs and suppresses the extension offer.
			$register_updates = new ExtensionUpdates(
				new ManagedReleaseUpdaterRegistrar( new \stdClass() ),
				static function ( string $plugin ): bool {
					unset( $plugin );
					throw new \RuntimeException( 'ghp_secret_register_extension_1234567890' );
				},
				fn (): array => array( $this->extension( 'Active' ) )
			);
			$register_updates->register();

			// 2. Throwing in admits() logs and returns false.
			$runtime = new class() {
				public mixed $admission = null;

				public function with_descriptor_admission( callable $admission ): object {
					$this->admission = $admission;
					return new class() {
						public function plugin( mixed ...$arguments ): object {
							unset( $arguments );
							return new class() {
								public function register(): bool {
									return true;
								}
							};
						}
					};
				}
			};

			$state          = new class() {
				public bool $throw_in_admits = false;
			};
			$admits_updates = new ExtensionUpdates(
				new ManagedReleaseUpdaterRegistrar( $runtime ),
				static function ( string $plugin ) use ( $state ): bool {
					unset( $plugin );
					if ( $state->throw_in_admits ) {
						throw new \RuntimeException( 'ghp_secret_admits_extension_1234567890' );
					}
					return false;
				},
				fn (): array => array( $this->extension( 'Active' ) )
			);
			$admits_updates->register();
			$state->throw_in_admits = true;
			self::assertFalse( ( $runtime->admission )( $this->descriptor() ) );

			// 3. Throwing in suppress() ownership check logs and suppresses the offer.
			$ineligible               = $this->extension( 'Active' );
			$ineligible['plugin']     = 'ineligible/ineligible.php';
			$ineligible['compatible'] = false;
			$suppress_updates         = new ExtensionUpdates(
				new ManagedReleaseUpdaterRegistrar( new \stdClass() ),
				static function ( string $plugin ): bool {
					unset( $plugin );
					throw new \RuntimeException( 'ghp_secret_suppress_extension_1234567890' );
				},
				static fn (): array => array( $ineligible )
			);
			$suppress_updates->register();
			self::assertSame( array(), $this->read_offers( array( 'ineligible/ineligible.php' => (object) array( 'new_version' => '1.2.4' ) ) ) );

			$lines           = array_column( $capture->snapshot()['entries'], 'line' );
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
			( new ExtensionUpdates(
				new ManagedReleaseUpdaterRegistrar( new \stdClass() ),
				static fn ( string $plugin ): bool => '' === $plugin && false,
				fn (): array => array( $this->extension( 'Active' ) )
			) )->register();
			$failing_target_runtime = new class() {
				public function with_descriptor_admission( callable $admission ): object {
					unset( $admission );
					return new class() {
						public function plugin( mixed ...$arguments ): object {
							unset( $arguments );
							return new class() {
								public function register(): bool {
									return false;
								}
							};
						}
					};
				}
			};
			( new ExtensionUpdates(
				new ManagedReleaseUpdaterRegistrar( $failing_target_runtime ),
				static fn ( string $plugin ): bool => '' === $plugin && false,
				fn (): array => array( $this->extension( 'Active' ) )
			) )->register();
			$all_lines = array_column( $capture->snapshot()['entries'], 'line' );
			self::assertCount( 5, $all_lines );
			self::assertStringContainsString( '"outcome_code":"registrar_unavailable"', $all_lines[3] );
			self::assertStringContainsString( '"outcome_code":"not_registered"', $all_lines[4] );
			foreach ( $all_lines as $line ) {
				self::assertStringContainsString( '"step":"extension_updates"', $line );
				self::assertStringNotContainsString( 'ghp_secret_', $line );
			}
		} finally {
			BoosterLogger::configure_capture( null );
			foreach ( (array) glob( $directory . '/*' ) as $file ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Isolated capture fixture.
				unlink( (string) $file );
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Isolated capture fixture.
			rmdir( $directory );
		}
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

	public function test_does_not_register_a_compatible_catalogue_extension_with_existing_management(): void {
		$runtime = new class() {
			public int $registrations = 0;

			public function with_descriptor_admission( callable $admission ): object {
				unset( $admission );
				$registrations = &$this->registrations;
				return new class( function () use ( &$registrations ): void {
					++$registrations;
				} ) {
					public function __construct( private \Closure $record ) {}

					public function plugin( mixed ...$arguments ): object {
						unset( $arguments );
						( $this->record )();
						return new class() {
							public function register(): bool {
								return true;
							}
						};
					}
				};
			}
		};
		$checked = array();
		$updates = new ExtensionUpdates(
			new ManagedReleaseUpdaterRegistrar( $runtime ),
			static function ( string $plugin ) use ( &$checked ): bool {
				$checked[] = $plugin;
				return true;
			},
			fn (): array => array( $this->extension( 'Installed, inactive' ) )
		);

		$updates->register();

		self::assertSame( array( 'example/example.php' ), $checked );
		self::assertSame( 0, $runtime->registrations );
	}

	#[RunInSeparateProcess]
	public function test_dependency_notice_uses_the_current_admin_shell_scope(): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

		foreach ( array( 'booster_page_ran-booster-extensions', 'plugins', 'dashboard', 'ran-booster_page_ran-booster-extensions' ) as $screen_id ) {
			$GLOBALS['ran_booster_notice_scope_screen']      = (object) array( 'id' => $screen_id );
			$GLOBALS['ran_booster_extension_update_actions'] = array();
			$this->unavailable_updates()->register();
			$notice = $GLOBALS['ran_booster_extension_update_actions']['admin_notices'][0];
			ob_start();
			$notice();
			$output = (string) ob_get_clean();
			ob_start();
			BoosterNoticeScope::render_shell_notices();
			$deferred = (string) ob_get_clean();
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
			ob_start();
			BoosterNoticeScope::render_shell_notices();
			self::assertSame( '', (string) ob_get_clean() );
		}
	}

	#[RunInSeparateProcess]
	public function test_dependency_notice_follows_translated_extensions_submenu_hook_prefix(): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

		$GLOBALS['ran_booster_test_plugin_page_hookname'] = static fn ( string $slug, string $parent_page ): string => 'ran-booster' === $parent_page ? 'propulseur_page_' . $slug : 'admin_page_' . $slug;

		foreach ( array( 'propulseur_page_ran-booster-extensions', 'booster_page_ran-booster-extensions' ) as $screen_id ) {
			$GLOBALS['ran_booster_notice_scope_screen']      = (object) array( 'id' => $screen_id );
			$GLOBALS['ran_booster_extension_update_actions'] = array();
			$this->unavailable_updates()->register();
			$notice = $GLOBALS['ran_booster_extension_update_actions']['admin_notices'][0];
			ob_start();
			$notice();
			$output = (string) ob_get_clean();
			ob_start();
			BoosterNoticeScope::render_shell_notices();
			$deferred = (string) ob_get_clean();

			self::assertSame( '', $output );
			if ( 'propulseur_page_ran-booster-extensions' === $screen_id ) {
				self::assertStringContainsString( 'notice notice-warning inline ran-wp-ui-notice', $deferred );
			} else {
				self::assertSame( '', $deferred );
			}
		}
	}

	#[RunInSeparateProcess]
	public function test_operation_guard_is_forwarded_and_short_circuits_admission_and_suppression(): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		$GLOBALS['ran_booster_extension_update_filters'] = array();
		if ( ! defined( 'WP_PLUGIN_DIR' ) ) {
			define( 'WP_PLUGIN_DIR', '/tmp/wp-plugins' );
		}
		$allowed                  = true;
		$recorded                 = array(
			'admission' => null,
			'guard'     => null,
		);
		$record                   = static function ( string $key, callable $callback ) use ( &$recorded ): void {
			$recorded[ $key ] = $callback;
		};
		$runtime                  = new class( $record ) {
			/** @param \Closure(string, callable): void $record */
			public function __construct( private \Closure $record ) {}
			public function with_descriptor_admission( callable $admission ): object {
				( $this->record )( 'admission', $admission );
				return clone $this;
			}
			public function with_operation_guard( callable $guard ): object {
				( $this->record )( 'guard', $guard );
				return clone $this;
			}
			public function plugin( mixed ...$arguments ): object {
				unset( $arguments );
				return new class() {
					public function register(): bool {
						return true;
					}
				};
			}
		};
		$ineligible               = $this->extension( 'Active' );
		$ineligible['plugin']     = 'ineligible/ineligible.php';
		$ineligible['compatible'] = false;
		$ownership_checks         = 0;

		$updates = new ExtensionUpdates(
			new ManagedReleaseUpdaterRegistrar( $runtime ),
			static function ( string $plugin ) use ( &$ownership_checks ): bool {
				unset( $plugin );
				++$ownership_checks;
				return false;
			},
			fn (): array => array( $this->extension( 'Active' ), $ineligible ),
			static function () use ( &$allowed ): bool {
				return $allowed;
			}
		);

		$updates->register();

		self::assertIsCallable( $recorded['guard'] );
		self::assertTrue( ( $recorded['guard'] )() );
		self::assertIsCallable( $recorded['admission'] );

		$allowed = false;
		self::assertFalse( ( $recorded['guard'] )() );
		self::assertFalse( ( $recorded['admission'] )( $this->descriptor() ) );

		$offer     = (object) array( 'new_version' => '1.2.4' );
		$remaining = $this->read_offers(
			array(
				'ineligible/ineligible.php' => $offer,
				'other/other.php'           => $offer,
			)
		);
		self::assertSame( array( 'other/other.php' => $offer ), $remaining );
		self::assertSame( 1, $ownership_checks, 'Post-latch suppression must drop offers without querying managed package ownership again.' );
	}

	#[RunInSeparateProcess]
	public function test_unavailable_registrar_stays_headless_without_callback_and_invokes_callback_once(): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		$GLOBALS['ran_booster_extension_update_actions'] = array();
		$GLOBALS['ran_booster_extension_update_filters'] = array();

		$second           = $this->extension( 'Active' );
		$second['plugin'] = 'second/second.php';
		$headless         = new ExtensionUpdates(
			new ManagedReleaseUpdaterRegistrar( new \stdClass() ),
			static fn ( string $plugin ): bool => '' === $plugin && false,
			fn (): array => array( $this->extension( 'Active' ), $second )
		);
		$headless->register();

		self::assertSame( array(), $GLOBALS['ran_booster_extension_update_actions'] );
		$offer = (object) array( 'new_version' => '1.2.4' );
		self::assertSame(
			array(),
			$this->read_offers(
				array(
					'example/example.php' => $offer,
					'second/second.php'   => $offer,
				)
			)
		);

		$calls     = 0;
		$with_hook = new ExtensionUpdates(
			new ManagedReleaseUpdaterRegistrar( new \stdClass() ),
			static fn ( string $plugin ): bool => '' === $plugin && false,
			fn (): array => array( $this->extension( 'Active' ), $second ),
			null,
			static function () use ( &$calls ): void {
				++$calls;
			}
		);
		$with_hook->register();

		self::assertSame( 1, $calls );
	}

	private function unavailable_updates(): ExtensionUpdates {
		return new ExtensionUpdates(
			new ManagedReleaseUpdaterRegistrar( new \stdClass() ),
			static fn ( string $plugin ): bool => '' === $plugin && false,
			fn (): array => array( $this->extension( 'Active' ) ),
			null,
			ExtensionsController::register_updates_unavailable_notice( ... )
		);
	}

	/** @return array<string, mixed> */
	private function extension( string $state ): array {
		return array(
			'plugin'               => 'example/example.php',
			'release_version'      => '1.2.3-beta.1',
			'asset_sha256'         => str_repeat( 'a', 64 ),
			'repository'           => 'owner/example',
			'repository_id'        => '42',
			'canonical_update_uri' => 'https://github.com/owner/example',
			'compatible'           => true,
			'state'                => $state,
		);
	}

	#[RunInSeparateProcess]
	public function test_shared_hook_stubs_leave_uninitialized_observer_globals_untouched(): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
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
