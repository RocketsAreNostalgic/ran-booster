<?php

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use RAN\Admin\PackageAdminController;
use RAN\Admin\PackagePagePresenter;
use RAN\PackageConnectionEligibility;
use RAN\PackageRepositoryRequestResolver;
use RAN\Dashboard;
use RAN\Deployment\BranchArchiveTransfer;
use RAN\Deployment\DeploymentCheckFailure;
use RAN\Deployment\DeploymentCoordinator;
use RAN\Deployment\DeploymentOutcome;
use RAN\Package;
use RAN\PackageOperation;
use RAN\PackageOperationService;
use RAN\PackageRemoval\PackageRemovalGateway;
use RAN\PackageRemoval\PackageRemovalService;
use RAN\Plugin;
use RAN\RepositoryProvider\ArchiveRequest;
use RAN\RepositoryProvider\PreparedArchive;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\RepositoryDescriptor;
use RAN\RepositoryProvider\RepositoryLookupRequest;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\Storage\Database;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\WordPress\WordPressUpdaterLock;
use RAN\WPBranchUpdater\V1\Archive\ArchiveValidator;
use RAN\WPBranchUpdater\V1\Runtime\BranchDeploymentDeclaration;
use RAN\WPBranchUpdater\V1\Runtime\ReasonedFailure;
use WP_Error;
use ZipArchive;

/**
 * Focused controller coverage for Branch Connect admission (#1424) and pinned older-build retry (#903).
 */
#[RunTestsInSeparateProcesses]
final class PackageConnectControllerTest extends TestCase {

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit lifecycle override.
	protected function setUp(): void {
		require_once dirname( __DIR__ ) . '/Support/WPError.php';
		require_once __DIR__ . '/PackageConnectControllerWordPressFunctions.php';
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		require_once dirname( __DIR__ ) . '/Deployment/PackageMutationGuardWordPressFunctions.php';

		if ( ! defined( 'WP_PLUGIN_DIR' ) ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Isolated process defines WordPress plugin directory for connect_facts().
			define( 'WP_PLUGIN_DIR', sys_get_temp_dir() . '/ran-booster-connect-controller-nonexistent' );
		}
		$GLOBALS['ran_booster_connect_controller'] = array(
			'status'       => 200,
			'capabilities' => array(
				'install_plugins' => true,
				'install_themes'  => true,
				'update_plugins'  => true,
				'update_themes'   => true,
				'manage_options'  => true,
			),
			'plugins'      => array(),
			'checked'      => array(),
		);
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit lifecycle override.
	protected function tearDown(): void {
		unset(
			$GLOBALS['ran_booster_connect_controller'],
			$GLOBALS['ran_booster_package_view_multisite'],
			$GLOBALS['ran_booster_theme_repository_test_themes'],
			$GLOBALS['ran_booster_theme_repository_test_installed'],
			$GLOBALS['ran_booster_test_environment_type'],
			$GLOBALS['ran_booster_test_home_url'],
			$GLOBALS['ran_booster_admin_view_filters'],
			$GLOBALS['wpdb']
		);
	}

	/** @return array<string, array{0: 'install-plugin'|'install-theme', 1: string, 2: string, 3: bool, 4: bool}> */
	public static function branch_connect_capability_provider(): array {
		return array(
			'plugin connect without update_plugins'       => array( 'install-plugin', 'example/example.php', 'update_plugins', true, false ),
			'theme connect without update_themes'         => array( 'install-theme', 'example-theme', 'update_themes', true, false ),
			'plugin fresh install without update_plugins' => array( 'install-plugin', '', 'update_plugins', false, false ),
			'theme fresh install without update_themes'   => array( 'install-theme', '', 'update_themes', false, false ),
			'plugin raw dry-run without update_plugins'   => array( 'install-plugin', '', 'update_plugins', false, true ),
			'theme raw dry-run without update_themes'     => array( 'install-theme', '', 'update_themes', false, true ),
		);
	}

	#[DataProvider( 'branch_connect_capability_provider' )]
	public function test_manage_requires_update_capability_for_connect_but_not_fresh_install( string $action, string $connect, string $missing_capability, bool $should_refuse, bool $forged_dry_run ): void {
		$GLOBALS['ran_booster_connect_controller']['capabilities'][ $missing_capability ] = false;
		$request = array(
			'provider'          => 'gh',
			'repository'        => 'owner/example',
			'branch'            => 'main',
			'deployment_policy' => 'manual',
		);
		if ( '' !== $connect ) {
			$request['connect']         = $connect;
			$request['confirm_replace'] = '1';
		}
		if ( $forged_dry_run ) {
			$request['dry-run']          = '1';
			$request['exact_identifier'] = '1';
			$request['connect_verified'] = 'install-plugin' === $action ? 'example/example.php' : 'example-theme';
			$request['connect_existing'] = '1';
			$request[ 'install-plugin' === $action ? 'file' : 'stylesheet' ] = 'install-plugin' === $action ? 'example/example.php' : 'example-theme';
		}
		$captured  = null;
		$dashboard = $this->createMock( Dashboard::class );
		$dashboard->expects( $should_refuse ? self::never() : self::once() )
			->method( 'post_package_operation' )
			->with(
				$action,
				self::callback(
					static function ( array $resolved ) use ( &$captured ): bool {
						$captured = $resolved;
						return true;
					}
				)
			)
			->willReturn( 'https://example.test/redirect' );
		if ( $should_refuse ) {
			$this->expectException( \RuntimeException::class );
			$this->expectExceptionMessage( 'wp_die:You do not have sufficient permissions to access this page.' );
		}
		self::assertSame( 'https://example.test/redirect', $this->controller( str_repeat( 'a', 40 ) )->manage( $dashboard, $action, $request, true ) );
		if ( ! $should_refuse ) {
			self::assertIsArray( $captured );
			self::assertArrayNotHasKey( 'connect_verified', $captured );
			self::assertArrayNotHasKey( 'connect_existing', $captured );
			$operation = PackageOperation::from_input( $action, $captured );
			self::assertFalse( $operation->connect_existing );
			self::assertNull( $operation->identifier );
		}
	}

	public function test_admit_connect_still_sets_connect_existing_for_working_copy_with_update_capability(): void {
		$identifier = 'wc-example/wc-example.php';
		$plugin_dir = rtrim( WP_PLUGIN_DIR, '/\\' ) . '/wc-example';
		$git_dir    = $plugin_dir . '/.git';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated temp test directory outside WordPress.
		mkdir( $git_dir, 0777, true );
		try {
			$GLOBALS['ran_booster_connect_controller']['plugins'] = array(
				$identifier => array(
					'Name'      => 'Working Copy',
					'Version'   => '1.0.0',
					'UpdateURI' => 'https://example.test/owner/example',
				),
			);
			$GLOBALS['ran_booster_connect_controller']['checked'] = array(
				$identifier => '1.0.0',
			);
			$captured  = null;
			$dashboard = $this->createMock( Dashboard::class );
			$dashboard->expects( self::never() )->method( 'add_message' );
			$dashboard->expects( self::once() )
				->method( 'post_package_operation' )
				->with(
					'install-plugin',
					self::callback(
						static function ( array $resolved ) use ( &$captured ): bool {
							$captured = $resolved;
							return true;
						}
					)
				)
				->willReturn( 'https://example.test/redirect' );

			$result = $this->controller( str_repeat( 'a', 40 ) )->manage(
				$dashboard,
				'install-plugin',
				array(
					'connect'           => $identifier,
					'provider'          => 'gh',
					'repository'        => 'owner/example',
					'branch'            => 'main',
					'deployment_policy' => 'disabled',
				),
				true
			);
			self::assertSame( 'https://example.test/redirect', $result );
			self::assertIsArray( $captured );
			self::assertArrayNotHasKey( 'dry-run', $captured );
			self::assertArrayNotHasKey( 'exact_identifier', $captured );
			self::assertSame( $identifier, $captured['connect_verified'] ?? null );
			self::assertTrue( $captured['connect_existing'] ?? null );
			$operation = PackageOperation::from_input( 'install-plugin', $captured, true, $identifier );
			self::assertTrue( $operation->connect_existing );
			self::assertSame( $identifier, $operation->identifier );
		} finally {
			foreach ( array( $git_dir, $plugin_dir, WP_PLUGIN_DIR ) as $cleanup_dir ) {
				if ( is_dir( $cleanup_dir ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Isolated temp test cleanup.
					rmdir( $cleanup_dir );
				}
			}
		}
	}

	public function test_admit_connect_accepts_mixed_case_valid_punctuation_and_over_191_byte_plugin_identifiers(): void {
		$long_identifier = 'example/' . str_repeat( 'a', 190 ) . '.php';
		self::assertGreaterThan( 191, strlen( $long_identifier ) );

		foreach ( array(
			'MixedCase/Main.php',
			'my-plugin/v1.0_main-file.php',
			$long_identifier,
		) as $identifier ) {
			$GLOBALS['ran_booster_connect_controller']['plugins'] = array(
				$identifier => array(
					'Name'      => 'Connect Target',
					'Version'   => '1.0.0',
					'UpdateURI' => 'https://example.test/owner/example',
				),
			);
			$GLOBALS['ran_booster_connect_controller']['checked'] = array(
				$identifier => '1.0.0',
			);

			$captured  = null;
			$dashboard = $this->createMock( Dashboard::class );
			$dashboard->expects( self::never() )->method( 'add_message' );
			$dashboard->expects( self::once() )
				->method( 'post_package_operation' )
				->with(
					'install-plugin',
					self::callback(
						static function ( array $resolved ) use ( &$captured ): bool {
							$captured = $resolved;
							return true;
						}
					)
				)
				->willReturn( 'https://example.test/redirect' );

			$controller = $this->controller( str_repeat( 'a', 40 ) );
			$result     = $controller->manage(
				$dashboard,
				'install-plugin',
				array(
					'connect'           => $identifier,
					'provider'          => 'gh',
					'repository'        => 'owner/example',
					'branch'            => 'main',
					'deployment_policy' => 'manual',
					'confirm_replace'   => '1',
				),
				true
			);

			self::assertSame( 'https://example.test/redirect', $result, $identifier );
			self::assertIsArray( $captured );
			self::assertSame( $identifier, $captured['connect_verified'] ?? null, $identifier );
		}
	}

	public function test_admit_connect_refuses_plugin_identifiers_unsupported_by_safe_identifier_policy(): void {
		foreach ( array(
			'my-plugin/a&b.php',
			'my-plugin/m%20ain.php',
			'my-plugin/a&amp;b.php',
			'my-plugin/_bootstrap.php',
		) as $identifier ) {
			$GLOBALS['ran_booster_connect_controller']['status']  = 200;
			$GLOBALS['ran_booster_connect_controller']['plugins'] = array(
				$identifier => array(
					'Name'      => 'Unsafe Connect Target',
					'Version'   => '1.0.0',
					'UpdateURI' => 'https://example.test/owner/example',
				),
			);
			$GLOBALS['ran_booster_connect_controller']['checked'] = array(
				$identifier => '1.0.0',
			);

			$captured_error = null;
			$dashboard      = $this->createMock( Dashboard::class );
			$dashboard->expects( self::never() )->method( 'post_package_operation' );
			$dashboard->expects( self::once() )
				->method( 'add_message' )
				->with(
					self::callback(
						static function ( mixed $message ) use ( &$captured_error ): bool {
							$captured_error = $message;
							return $message instanceof WP_Error;
						}
					)
				);

			$result = $this->controller( str_repeat( 'a', 40 ) )->manage(
				$dashboard,
				'install-plugin',
				array(
					'connect'           => $identifier,
					'provider'          => 'gh',
					'repository'        => 'owner/example',
					'branch'            => 'main',
					'deployment_policy' => 'manual',
					'confirm_replace'   => '1',
				),
				true
			);

			self::assertFalse( $result, $identifier );
			self::assertSame( 400, $GLOBALS['ran_booster_connect_controller']['status'], $identifier );
			self::assertInstanceOf( WP_Error::class, $captured_error, $identifier );
			self::assertSame( 'ran_booster_connect_refused', $captured_error->get_error_code(), $identifier );
			self::assertSame( 'This plugin can\'t be connected. Choose another plugin, or refresh the page.', $captured_error->get_error_message(), $identifier );
		}
	}

	public function test_connect_facts_refuses_booster_folder_case_insensitively(): void {
		foreach ( array( 'ran-booster/ran-booster.php', 'RAN-Booster/ran-booster.php', 'ran-booster/extra.php' ) as $identifier ) {
			$GLOBALS['ran_booster_connect_controller']['plugins'] = array(
				$identifier => array(
					'Name'      => 'Booster',
					'Version'   => '1.0.0',
					'UpdateURI' => '',
				),
			);

			self::assertNull( PackageConnectionEligibility::connect_facts( 'plugin', $identifier ), $identifier );
		}
	}

	public function test_downgrade_blocked_records_the_exact_commit_and_pinned_retry_fails_closed_if_branch_moved(): void {
		$blocked_commit = str_repeat( 'a', 40 );
		$moved_commit   = str_repeat( 'b', 40 );
		$identifier     = 'example/example.php';
		$GLOBALS['ran_booster_connect_controller']['plugins'] = array(
			$identifier => array(
				'Name'      => 'Example',
				'Version'   => '2.0.0',
				'UpdateURI' => 'https://example.test/owner/example',
			),
		);
		$GLOBALS['ran_booster_connect_controller']['checked'] = array(
			$identifier => '2.0.0',
		);

		// 1. A downgrade_blocked outcome in perform() returns 409 and records the exact blocked commit SHA.
		$coordinator = new class( $blocked_commit ) extends DeploymentCoordinator {
			public function __construct( private readonly string $commit ) {}
			public function execute_connect( PackageOperation $command, string $identifier, \Closure $ready ): array {
				unset( $command, $identifier, $ready );
				return array(
					'status'         => 'failed',
					'correlation_id' => str_repeat( 'c', 32 ),
					'outcome_code'   => DeploymentOutcome::CODE_DOWNGRADE_BLOCKED,
					'resolved_ref'   => $this->commit,
				);
			}
		};
		$plugins     = new class() extends PluginRepository {
			public function __construct() {}
			/** @phpstan-pure */
			public function has_management_record( mixed $identifier ): bool {
				unset( $identifier );
				return false;
			}
		};
		$operations  = $this->operations_service(
			$plugins,
			$this->createStub( ThemeRepository::class ),
			$coordinator
		);
		$controller  = $this->controller( $blocked_commit, $operations );
		$dashboard   = $this->createStub( Dashboard::class );

		$performed = $controller->perform(
			$dashboard,
			'install-plugin',
			array(
				'provider'                            => 'gh',
				'repository'                          => 'owner/example',
				'branch'                              => 'main',
				'package_slug'                        => 'example',
				'provider_repository_id'              => 'R_example',
				'provider_repository_identity_source' => 'resolved',
				'deployment_policy'                   => 'manual',
				'connect_verified'                    => $identifier,
			),
			array(),
			static function (): void {}
		);

		self::assertFalse( $performed );
		self::assertSame( 409, $GLOBALS['ran_booster_connect_controller']['status'] );
		self::assertSame( $blocked_commit, PackagePagePresenter::plugin()->take_connect_older() );
		self::assertNull( PackagePagePresenter::plugin()->take_connect_older() );

		// 2. Retry with confirm_older=1 and matching commit pins selected_commit to that exact commit.
		$matching_request = $this->run_manage_retry( $blocked_commit, $blocked_commit );
		self::assertSame( $blocked_commit, $matching_request['selected_commit'] ?? null );

		// 3. Retry when the branch moved to a different commit fails closed (does not set selected_commit).
		$moved_request = $this->run_manage_retry( $moved_commit, $blocked_commit );
		self::assertArrayNotHasKey( 'selected_commit', $moved_request );

		// 4. Retry with missing or malformed connect_older_commit fails closed.
		self::assertArrayNotHasKey( 'selected_commit', $this->run_manage_retry( $blocked_commit, '' ) );
		self::assertArrayNotHasKey( 'selected_commit', $this->run_manage_retry( $blocked_commit, 'not-a-sha' ) );
	}

	public function test_direct_install_refusal_includes_escaped_connect_link_for_unmanaged_plugin_and_theme(): void {
		$GLOBALS['ran_booster_connect_controller']['plugins'] = array(
			'example/example.php' => array(
				'Name'        => 'Example <Widget> & Co',
				'PluginURI'   => '',
				'Version'     => '1.0.0',
				'Description' => '',
				'Author'      => '',
				'AuthorURI'   => '',
				'TextDomain'  => '',
				'DomainPath'  => '',
				'Network'     => false,
				'Title'       => 'Example <Widget> & Co',
				'AuthorName'  => '',
				'UpdateURI'   => 'https://example.test/owner/example',
			),
		);
		$GLOBALS['ran_booster_connect_controller']['checked'] = array(
			'example/example.php' => '1.0.0',
		);

		$plugins     = new class() extends PluginRepository {
			public function __construct() {}
			/** @phpstan-pure */
			public function has_managed_folder( string $slug ): bool {
				unset( $slug );
				return false;
			}
		};
		$themes      = new class() extends ThemeRepository {
			public function __construct() {}
			/** @phpstan-pure */
			public function has_managed_folder( string $slug ): bool {
				unset( $slug );
				return false;
			}
		};
		$coordinator = new class() extends DeploymentCoordinator {
			public function __construct() {}
			public function execute_manual( PackageOperation $command ): array {
				unset( $command );
				throw new DeploymentCheckFailure( DeploymentOutcome::CODE_DEPLOYMENT_DESTINATION_EXISTS, 'Destination already exists.' );
			}
		};
		$operations  = $this->operations_service( $plugins, $themes, $coordinator );

		$controller = $this->controller( str_repeat( 'a', 40 ), $operations, $plugins, $themes );
		$dashboard  = $this->createStub( Dashboard::class );

		// 1. Unmanaged plugin refusal includes escaped Connect <Package Name> instead link with prefill args.
		$captured = null;
		$result   = $controller->perform(
			$dashboard,
			'install-plugin',
			array(
				'provider'                            => 'gh',
				'repository'                          => 'owner/example',
				'branch'                              => 'main',
				'package_slug'                        => 'example',
				'provider_repository_id'              => 'R_example',
				'provider_repository_identity_source' => 'resolved',
				'deployment_policy'                   => 'manual',
			),
			array(),
			static function ( mixed $message ) use ( &$captured ): void {
				$captured = $message;
			}
		);

		self::assertFalse( $result );
		self::assertInstanceOf( WP_Error::class, $captured );
		self::assertSame( 'ran_booster_refused_deployment_destination_exists', $captured->get_error_code() );
		self::assertStringContainsString(
			'<a href="https://example.test/wp-admin/admin.php?page=ran-booster-plugins-create&amp;connect=example%2Fexample.php&amp;provider=gh&amp;repository=owner%2Fexample">Connect Example &lt;Widget&gt; &amp; Co instead</a>',
			$captured->get_error_message()
		);

		// 1b. package_already_exists refusal also preserves its non-overwrite text and appends Connect <Package Name> instead.
		$folder_coordinator = new class() extends DeploymentCoordinator {
			public function __construct() {}
			public function execute_manual( PackageOperation $command ): array {
				unset( $command );
				throw \RAN\Deployment\DeploymentStorageFailure::folder_managed();
			}
		};
		$folder_controller  = $this->controller(
			str_repeat( 'a', 40 ),
			$this->operations_service( $plugins, $themes, $folder_coordinator ),
			$plugins,
			$themes
		);
		$already_captured   = null;
		$folder_controller->perform(
			$dashboard,
			'install-plugin',
			array(
				'provider'                            => 'gh',
				'repository'                          => 'owner/example',
				'branch'                              => 'main',
				'package_slug'                        => 'example',
				'provider_repository_id'              => 'R_example',
				'provider_repository_identity_source' => 'resolved',
				'deployment_policy'                   => 'manual',
			),
			array(),
			static function ( mixed $message ) use ( &$already_captured ): void {
				$already_captured = $message;
			}
		);
		self::assertInstanceOf( WP_Error::class, $already_captured );
		self::assertSame( 'ran_booster_refused_package_already_exists', $already_captured->get_error_code() );
		self::assertStringContainsString(
			'That plugin or theme is already installed or managed. No package was overwritten.',
			$already_captured->get_error_message()
		);
		self::assertStringContainsString(
			'<a href="https://example.test/wp-admin/admin.php?page=ran-booster-plugins-create&amp;connect=example%2Fexample.php&amp;provider=gh&amp;repository=owner%2Fexample">Connect Example &lt;Widget&gt; &amp; Co instead</a>',
			$already_captured->get_error_message()
		);

		// 2. Multisite builds the network admin Connect URL.
		$GLOBALS['ran_booster_package_view_multisite'] = true;
		$multisite_captured                            = null;
		$controller->perform(
			$dashboard,
			'install-plugin',
			array(
				'provider'                            => 'gh',
				'repository'                          => 'owner/example',
				'branch'                              => 'main',
				'package_slug'                        => 'example',
				'provider_repository_id'              => 'R_example',
				'provider_repository_identity_source' => 'resolved',
				'deployment_policy'                   => 'manual',
			),
			array(),
			static function ( mixed $message ) use ( &$multisite_captured ): void {
				$multisite_captured = $message;
			}
		);
		$GLOBALS['ran_booster_package_view_multisite'] = false;
		self::assertInstanceOf( WP_Error::class, $multisite_captured );
		self::assertStringContainsString(
			'https://example.test/wp-admin/network/admin.php?page=ran-booster-plugins-create&amp;connect=example%2Fexample.php',
			$multisite_captured->get_error_message()
		);

		// 3. Unmanaged theme refusal links to themes-create with Connect <Theme Name> instead.
		$GLOBALS['ran_booster_theme_repository_test_themes'] = array(
			'example-theme' => new class() {
				public function exists(): bool {
					return true;
				}
				public function errors(): false {
					return false;
				}
				public function get( string $header ): string {
					return match ( $header ) {
						'Name'      => 'Example Theme',
						'UpdateURI' => 'https://example.test/owner/example-theme',
						'Version'   => '1.0.0',
						default     => '',
					};
				}
			},
		);
		$theme_captured                                      = null;
		$controller->perform(
			$dashboard,
			'install-theme',
			array(
				'provider'                            => 'gh',
				'repository'                          => 'owner/example-theme',
				'branch'                              => 'main',
				'package_slug'                        => 'example-theme',
				'provider_repository_id'              => 'R_theme',
				'provider_repository_identity_source' => 'resolved',
				'deployment_policy'                   => 'manual',
			),
			array(),
			static function ( mixed $message ) use ( &$theme_captured ): void {
				$theme_captured = $message;
			}
		);
		self::assertInstanceOf( WP_Error::class, $theme_captured );
		self::assertStringContainsString(
			'<a href="https://example.test/wp-admin/admin.php?page=ran-booster-themes-create&amp;connect=example-theme&amp;provider=gh&amp;repository=owner%2Fexample-theme">Connect Example Theme instead</a>',
			$theme_captured->get_error_message()
		);

		// 4. Update URI pointing to a different repository omits the Connect link.
		$mismatch_captured = null;
		$folder_controller->perform(
			$dashboard,
			'install-plugin',
			array(
				'provider'                            => 'gh',
				'repository'                          => 'other/example',
				'branch'                              => 'main',
				'package_slug'                        => 'example',
				'provider_repository_id'              => 'R_other',
				'provider_repository_identity_source' => 'resolved',
				'deployment_policy'                   => 'manual',
			),
			array(),
			static function ( mixed $message ) use ( &$mismatch_captured ): void {
				$mismatch_captured = $message;
			}
		);
		self::assertInstanceOf( WP_Error::class, $mismatch_captured );
		self::assertSame(
			'That plugin or theme is already installed or managed. No package was overwritten.',
			$mismatch_captured->get_error_message()
		);

		// 5. Missing install or update capability omits the Connect link.
		foreach ( array( 'install_plugins', 'update_plugins' ) as $missing_capability ) {
			$GLOBALS['ran_booster_connect_controller']['capabilities']['install_plugins']     = true;
			$GLOBALS['ran_booster_connect_controller']['capabilities']['update_plugins']      = true;
			$GLOBALS['ran_booster_connect_controller']['capabilities'][ $missing_capability ] = false;
			$no_cap_captured = null;
			$folder_controller->perform(
				$dashboard,
				'install-plugin',
				array(
					'provider'                            => 'gh',
					'repository'                          => 'owner/example',
					'branch'                              => 'main',
					'package_slug'                        => 'example',
					'provider_repository_id'              => 'R_example',
					'provider_repository_identity_source' => 'resolved',
					'deployment_policy'                   => 'manual',
				),
				array(),
				static function ( mixed $message ) use ( &$no_cap_captured ): void {
					$no_cap_captured = $message;
				}
			);
			self::assertInstanceOf( WP_Error::class, $no_cap_captured, $missing_capability );
			self::assertSame(
				'That plugin or theme is already installed or managed. No package was overwritten.',
				$no_cap_captured->get_error_message(),
				$missing_capability
			);
		}
	}

	public function test_direct_install_refusal_omits_connect_link_when_managed_folder_has_renamed_main_file_or_theme_dirs_collide(): void {
		$dashboard   = $this->createStub( Dashboard::class );
		$coordinator = new class() extends DeploymentCoordinator {
			public function __construct() {}
			public function execute_manual( PackageOperation $command ): array {
				unset( $command );
				throw \RAN\Deployment\DeploymentStorageFailure::folder_managed();
			}
		};

		// 1. A persisted managed row for example/old-main.php still owns folder "example" even when WordPress only sees example/new-main.php.
		$GLOBALS['ran_booster_connect_controller']['plugins'] = array(
			'example/new-main.php' => array(
				'Name'        => 'Renamed Example',
				'PluginURI'   => '',
				'Version'     => '1.0.0',
				'Description' => '',
				'Author'      => '',
				'AuthorURI'   => '',
				'TextDomain'  => '',
				'DomainPath'  => '',
				'Network'     => false,
				'Title'       => 'Renamed Example',
				'AuthorName'  => '',
				'UpdateURI'   => 'https://example.test/owner/example',
			),
		);
		$GLOBALS['ran_booster_connect_controller']['checked'] = array(
			'example/new-main.php' => '1.0.0',
		);
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolated test process supplies a lightweight wpdb double for persisted-row folder checks.
		$GLOBALS['wpdb']    = new class() {
			public string $prefix     = 'wp_';
			public string $last_error = '';

			public function prepare( string $query, mixed ...$args ): string {
				unset( $args );
				return $query;
			}

			/** @return list<object> */
			public function get_results( string $query ): array {
				unset( $query );
				return array(
					(object) array(
						'package'      => 'example/old-main.php',
						'package_type' => 1,
					),
				);
			}
		};
		$database           = new class() extends Database {
			public function ensure_ready(): void {}
		};
		$real_plugins       = new PluginRepository( $database );
		$unmanaged_themes   = new class() extends ThemeRepository {
			public function __construct() {}
			/** @phpstan-pure */
			public function has_managed_folder( string $slug ): bool {
				unset( $slug );
				return false;
			}
		};
		$renamed_controller = $this->controller(
			str_repeat( 'a', 40 ),
			$this->operations_service( $real_plugins, $unmanaged_themes, $coordinator ),
			$real_plugins,
			$unmanaged_themes
		);
		$renamed_captured   = null;
		$renamed_controller->perform(
			$dashboard,
			'install-plugin',
			array(
				'provider'                            => 'gh',
				'repository'                          => 'owner/example',
				'branch'                              => 'main',
				'package_slug'                        => 'example',
				'provider_repository_id'              => 'R_example',
				'provider_repository_identity_source' => 'resolved',
				'deployment_policy'                   => 'manual',
			),
			array(),
			static function ( mixed $message ) use ( &$renamed_captured ): void {
				$renamed_captured = $message;
			}
		);
		self::assertInstanceOf( WP_Error::class, $renamed_captured );
		self::assertSame(
			'That plugin or theme is already installed or managed. No package was overwritten.',
			$renamed_captured->get_error_message()
		);

		// 2. Multiple case-colliding installed theme directories omit the Connect link rather than picking the first.
		$make_theme  = static function ( string $name ): object {
			return new class( $name ) {
				public function __construct( private readonly string $name ) {}
				public function exists(): bool {
					return true;
				}
				public function errors(): false {
					return false;
				}
				public function get( string $header ): string {
					return match ( $header ) {
						'Name'      => $this->name,
						'UpdateURI' => 'https://example.test/owner/example-theme',
						'Version'   => '1.0.0',
						default     => '',
					};
				}
			};
		};
		$lower_theme = $make_theme( 'Example Theme Lower' );
		$upper_theme = $make_theme( 'Example Theme Upper' );
		$GLOBALS['ran_booster_theme_repository_test_installed'] = array(
			'example-theme' => $lower_theme,
			'Example-Theme' => $upper_theme,
		);
		$GLOBALS['ran_booster_theme_repository_test_themes']    = array(
			'example-theme' => $lower_theme,
			'Example-Theme' => $upper_theme,
		);
		$unmanaged_plugins                                      = new class() extends PluginRepository {
			public function __construct() {}
			/** @phpstan-pure */
			public function has_managed_folder( string $slug ): bool {
				unset( $slug );
				return false;
			}
		};
		$theme_controller                                       = $this->controller(
			str_repeat( 'a', 40 ),
			$this->operations_service( $unmanaged_plugins, $unmanaged_themes, $coordinator ),
			$unmanaged_plugins,
			$unmanaged_themes
		);
		$colliding_theme_captured                               = null;
		$theme_controller->perform(
			$dashboard,
			'install-theme',
			array(
				'provider'                            => 'gh',
				'repository'                          => 'owner/example-theme',
				'branch'                              => 'main',
				'package_slug'                        => 'example-theme',
				'provider_repository_id'              => 'R_theme',
				'provider_repository_identity_source' => 'resolved',
				'deployment_policy'                   => 'manual',
			),
			array(),
			static function ( mixed $message ) use ( &$colliding_theme_captured ): void {
				$colliding_theme_captured = $message;
			}
		);
		self::assertInstanceOf( WP_Error::class, $colliding_theme_captured );
		self::assertSame(
			'That plugin or theme is already installed or managed. No package was overwritten.',
			$colliding_theme_captured->get_error_message()
		);
	}

	public function test_wordpress_org_branch_connect_enforces_source_gate_cache_refresh_transient_drift_and_main_file_match(): void {
		$plugin_id = 'akismet/akismet.php';
		$theme_id  = 'twentytwentyfive';
		$wporg_p   = (object) json_decode( '{"id":"w.org/plugins/akismet","plugin":"akismet/akismet.php","new_version":"5.4","url":"https://wordpress.org/plugins/akismet/","package":"https://downloads.wordpress.org/plugin/akismet.5.4.zip"}', true, 512, JSON_THROW_ON_ERROR );
		$wporg_t   = json_decode( '{"theme":"twentytwentyfive","new_version":"1.1","url":"https://wordpress.org/themes/twentytwentyfive/","package":""}', true, 512, JSON_THROW_ON_ERROR );

		$GLOBALS['ran_booster_connect_controller']['plugins']          = array( $plugin_id => array_combine( array( 'Name', 'Version', 'UpdateURI' ), array( 'Akismet', '5.0', '' ) ) );
		$GLOBALS['ran_booster_connect_controller']['plugin_transient'] = (object) array_combine( array( 'last_checked', 'checked', 'response', 'no_update' ), array( 1700000000, array( $plugin_id => '5.0' ), array( $plugin_id => $wporg_p ), array() ) );
		$GLOBALS['ran_booster_connect_controller']['theme_transient']  = (object) array_combine( array( 'last_checked', 'checked', 'response', 'no_update' ), array( 1700000000, array( $theme_id => '1.1' ), array(), array( $theme_id => $wporg_t ) ) );
		$GLOBALS['ran_booster_theme_repository_test_themes']           = array(
			$theme_id => new class() {
				public function exists(): bool {
					return true;
				}
				public function errors(): false {
					return false;
				}
				public function get( string $header ): string {
					return match ( $header ) {
						'Name'    => 'Twenty Twenty-Five',
						'Version' => '1.1',
						default   => '',
					};
				}
			},
		);

		// 1. Allowed branch sources admit both WordPress.org plugin and theme and refresh DB option caches.
		foreach ( array( array( 'install-plugin', $plugin_id, '_site_transient_update_plugins' ), array( 'install-theme', $theme_id, '_site_transient_update_themes' ) ) as [ $action, $id, $option_key ] ) {
			$GLOBALS['ran_booster_connect_controller']['cache_deletes'] = array();
			$captured  = null;
			$dashboard = $this->createMock( Dashboard::class );
			$dashboard->expects( self::never() )->method( 'add_message' );
			$dashboard->expects( self::once() )->method( 'post_package_operation' )->with(
				$action,
				self::callback(
					static function ( array $resolved ) use ( &$captured ): bool {
						$captured = $resolved;
						return true;
					}
				)
			)->willReturn( 'https://example.test/redirect' );
			self::assertSame( 'https://example.test/redirect', $this->controller( str_repeat( 'a', 40 ) )->manage( $dashboard, $action, array_combine( array( 'connect', 'provider', 'repository', 'branch', 'deployment_policy', 'confirm_replace' ), array( $id, 'gh', 'owner/example', 'main', 'manual', '1' ) ), true ), $action );
			self::assertSame( $id, $captured['connect_verified'] ?? null, $action );
			self::assertSame( array( array( 'options', $option_key ), array( 'options', 'alloptions' ), array( 'options', 'notoptions' ) ), $GLOBALS['ran_booster_connect_controller']['cache_deletes'], $action );
		}

		// 2. Capture connect_ready() for plugin and theme: refreshes cache (single-site & multisite, skipping external object cache), rejects rival drift and paused gate.
		$ready_closure = null;
		$coordinator   = new class( $ready_closure ) extends DeploymentCoordinator {
			/** @param (\Closure(Package): bool)|null $captured */
			public function __construct( private ?\Closure &$captured ) {}
			public function execute_connect( PackageOperation $command, string $identifier, \Closure $ready ): array {
				unset( $command, $identifier );
				$this->captured = $ready;
				return array_combine( array( 'status', 'correlation_id', 'outcome_code' ), array( 'failed', str_repeat( 'c', 32 ), DeploymentOutcome::CODE_DEPLOYMENT_SNAPSHOT_CHANGED ) );
			}
		};
		$plugins       = new class() extends PluginRepository {
			public function __construct() {}
			/** @phpstan-pure */
			public function has_management_record( mixed $identifier ): bool {
				unset( $identifier );
				return false;
			}
		};
		$themes        = new class() extends ThemeRepository {
			public function __construct() {}
			/** @phpstan-pure */
			public function has_management_record( mixed $identifier ): bool {
				unset( $identifier );
				return false;
			}
		};
		$controller    = $this->controller( str_repeat( 'a', 40 ), $this->operations_service( $plugins, $themes, $coordinator ) );
		$base_input    = array_combine( array( 'provider', 'repository', 'branch', 'provider_repository_id', 'provider_repository_identity_source', 'deployment_policy' ), array( 'gh', 'owner/example', 'main', 'R_example', 'resolved', 'manual' ) );

		$controller->perform( $this->createStub( Dashboard::class ), 'install-theme', $base_input + array_combine( array( 'package_slug', 'connect_verified' ), array( $theme_id, $theme_id ) ), array(), static function (): void {} );
		self::assertInstanceOf( \Closure::class, $ready_closure );
		$theme_pkg = new class( $theme_id ) extends \RAN\Theme {
			public function __construct( private readonly string $id = '' ) {}
			public function get_identifier(): string {
				return $this->id;
			}
		};
		$GLOBALS['ran_booster_connect_controller']['cache_deletes'] = array();
		self::assertTrue( $ready_closure( $theme_pkg ) );
		self::assertSame( array( array( 'options', '_site_transient_update_themes' ), array( 'options', 'alloptions' ), array( 'options', 'notoptions' ) ), $GLOBALS['ran_booster_connect_controller']['cache_deletes'] );

		$GLOBALS['ran_booster_connect_controller']['cache_deletes']    = array();
		$GLOBALS['ran_booster_connect_controller']['cache_gets']       = array();
		$GLOBALS['ran_booster_connect_controller']['ext_object_cache'] = true;
		self::assertTrue( $ready_closure( $theme_pkg ) );
		self::assertSame( array(), $GLOBALS['ran_booster_connect_controller']['cache_deletes'] );
		self::assertSame( array( array( 'site-transient', 'update_themes', true ) ), $GLOBALS['ran_booster_connect_controller']['cache_gets'] );

		// External object-cache forced persistent read governs over stale get_site_transient() and honors site_transient_* and pre_site_transient_* filters.
		$rival_theme = (object) array_combine( array( 'last_checked', 'checked', 'response', 'no_update' ), array( 1700000000, array( $theme_id => '1.1' ), array( $theme_id => array( 'url' => 'https://vendor.example/t/' ) ), array() ) );
		$GLOBALS['ran_booster_connect_controller']['ext_cache_value'] = $rival_theme;
		$GLOBALS['ran_booster_connect_controller']['cache_gets']      = array();
		self::assertFalse( $ready_closure( $theme_pkg ) );
		self::assertSame( array( array( 'site-transient', 'update_themes', true ) ), $GLOBALS['ran_booster_connect_controller']['cache_gets'] );

		$valid_theme                               = $GLOBALS['ran_booster_connect_controller']['theme_transient'];
		$GLOBALS['ran_booster_admin_view_filters'] = array(
			'site_transient_update_themes' => array( static fn (): object => $valid_theme ),
		);
		self::assertTrue( $ready_closure( $theme_pkg ) );

		$GLOBALS['ran_booster_connect_controller']['cache_gets'] = array();
		$GLOBALS['ran_booster_admin_view_filters']               = array(
			'pre_site_transient_update_themes' => array( static fn (): object => $rival_theme ),
		);
		self::assertFalse( $ready_closure( $theme_pkg ) );
		self::assertSame( array(), $GLOBALS['ran_booster_connect_controller']['cache_gets'] );
		self::assertSame( array(), $GLOBALS['ran_booster_connect_controller']['cache_deletes'] );

		unset( $GLOBALS['ran_booster_connect_controller']['ext_cache_value'], $GLOBALS['ran_booster_admin_view_filters'] );
		$GLOBALS['ran_booster_connect_controller']['ext_object_cache'] = false;

		$controller->perform( $this->createStub( Dashboard::class ), 'install-plugin', $base_input + array_combine( array( 'package_slug', 'connect_verified' ), array( 'akismet', $plugin_id ) ), array(), static function (): void {} );
		self::assertInstanceOf( \Closure::class, $ready_closure );
		$plugin_pkg = new class( $plugin_id ) extends Plugin {
			public function __construct( private readonly string $id = '' ) {}
			public function get_identifier(): string {
				return $this->id;
			}
		};
		$GLOBALS['ran_booster_connect_controller']['cache_deletes'] = array();
		$GLOBALS['ran_booster_package_view_multisite']              = true;
		self::assertTrue( $ready_closure( $plugin_pkg ) );
		self::assertSame( array( array( 'site-options', '1:_site_transient_update_plugins' ), array( 'site-options', '1:notoptions' ) ), $GLOBALS['ran_booster_connect_controller']['cache_deletes'] );
		$GLOBALS['ran_booster_package_view_multisite'] = false;

		// Rival transient drift under lock refuses connect_ready().
		$GLOBALS['ran_booster_connect_controller']['plugin_transient']->response[ $plugin_id ] = (object) array_combine( array( 'id', 'url', 'package' ), array( 'w.org/plugins/akismet', 'https://wordpress.org/plugins/akismet/', 'https://vendor.example/akismet-pro.zip' ) );
		self::assertFalse( $ready_closure( $plugin_pkg ) );

		// Restored transient + paused PackageSourceGate refuses both connect_ready() and admit_connect().
		$GLOBALS['ran_booster_connect_controller']['plugin_transient']->response[ $plugin_id ] = $wporg_p;
		$GLOBALS['ran_booster_test_environment_type'] = 'production';
		$GLOBALS['ran_booster_test_home_url']         = 'https://example.com';
		self::assertFalse( $ready_closure( $plugin_pkg ) );
		$paused_error = null;
		$paused_dash  = $this->createMock( Dashboard::class );
		$paused_dash->expects( self::never() )->method( 'post_package_operation' );
		$paused_dash->expects( self::once() )->method( 'add_message' )->with(
			self::callback(
				static function ( mixed $m ) use ( &$paused_error ): bool {
					$paused_error = $m;
					return $m instanceof WP_Error;
				}
			)
		);
		self::assertFalse( $this->controller( str_repeat( 'a', 40 ) )->manage( $paused_dash, 'install-plugin', array_combine( array( 'connect', 'provider', 'repository', 'branch', 'deployment_policy', 'confirm_replace' ), array( $plugin_id, 'gh', 'owner/example', 'main', 'manual', '1' ) ), true ) );
		self::assertSame( 400, $GLOBALS['ran_booster_connect_controller']['status'] );
		self::assertInstanceOf( WP_Error::class, $paused_error );
		self::assertSame( 'ran_booster_connect_refused', $paused_error->get_error_code() );

		// 3. Main-file mismatch on WordPress.org branch connect is rejected by ArchiveValidator.
		$zip_path = tempnam( sys_get_temp_dir(), 'ran-wporg-connect-' );
		self::assertIsString( $zip_path );
		try {
			$zip = new ZipArchive();
			self::assertTrue( true === $zip->open( $zip_path, ZipArchive::OVERWRITE ) );
			$zip->addFromString( 'owner-akismet-abc1234/wrong-main.php', "<?php\n/**\n * Plugin Name: Akismet\n * Version: 5.5\n */\n" );
			$zip->close();
			try {
				( new ArchiveValidator() )->validate( $zip_path, new BranchDeploymentDeclaration( '1', 'plugin', 'akismet', 'owner/akismet', 'R_akismet', 'main', null, 'update', null, $plugin_id ), $plugin_id, 10 * 1024 * 1024, 50 * 1024 * 1024, '6.5', '8.3' );
				self::fail( 'ArchiveValidator must reject a mismatched main file.' );
			} catch ( ReasonedFailure $failure ) {
				self::assertSame( DeploymentOutcome::CODE_PACKAGE_IDENTITY_MISMATCH, BranchArchiveTransfer::VALIDATOR_OUTCOMES[ $failure->getCode() ] ?? null );
			}
		} finally {
			if ( is_file( $zip_path ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Clean up isolated temp ZIP fixture.
				unlink( $zip_path );
			}
		}
	}

	private function operations_service(
		PluginRepository $plugins,
		ThemeRepository $themes,
		DeploymentCoordinator $coordinator
	): PackageOperationService {
		$lock = $this->createStub( WordPressUpdaterLock::class );
		return new PackageOperationService(
			$plugins,
			$themes,
			$coordinator,
			new PackageRemovalService(
				$plugins,
				$themes,
				$this->createStub( PackageRemovalGateway::class ),
				null,
				$lock
			),
			$lock
		);
	}

	/** @return array<string, mixed> */
	private function run_manage_retry( string $current_head, string $submitted_commit ): array {
		$captured  = null;
		$dashboard = $this->createMock( Dashboard::class );
		$dashboard->expects( self::never() )->method( 'add_message' );
		$dashboard->expects( self::once() )
			->method( 'post_package_operation' )
			->with(
				'install-plugin',
				self::callback(
					static function ( array $resolved ) use ( &$captured ): bool {
						$captured = $resolved;
						return true;
					}
				)
			)
			->willReturn( 'https://example.test/redirect' );

		$result = $this->controller( $current_head )->manage(
			$dashboard,
			'install-plugin',
			array(
				'connect'              => 'example/example.php',
				'provider'             => 'gh',
				'repository'           => 'owner/example',
				'branch'               => 'main',
				'deployment_policy'    => 'manual',
				'confirm_replace'      => '1',
				'confirm_older'        => '1',
				'connect_older_commit' => $submitted_commit,
			),
			true
		);

		self::assertSame( 'https://example.test/redirect', $result );
		self::assertIsArray( $captured );

		return $captured;
	}

	private function controller(
		string $head_commit,
		?PackageOperationService $operations = null,
		?PluginRepository $plugins = null,
		?ThemeRepository $themes = null
	): PackageAdminController {
		$provider  = new class( $head_commit ) implements RepositoryProvider {
			use \RAN\Tests\RepositoryProvider\Support\SuppliesProviderDiagnostics;

			public function __construct( private readonly string $commit ) {}

			public function get_metadata(): ProviderMetadata {
				return new ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub', 'https://example.test/', 'Owner' );
			}

			public function resolve_repository( RepositoryLookupRequest $request ): RepositoryDescriptor {
				return new RepositoryDescriptor(
					ProviderCode::parse( 'gh' ),
					$request->locator,
					'example',
					'R_example',
					false,
					'main',
					$request->credential_id
				);
			}

			public function prepare_archive( ArchiveRequest $request ): PreparedArchive {
				unset( $request );
				return new \RAN\Tests\RepositoryProvider\Support\ExternalFixturePreparedArchive( 'https://example.test/archive.zip', $this->commit );
			}
		};
		$providers = new ProviderRegistry( array( $provider ) );

		return new PackageAdminController(
			operations: $operations,
			repositories: new PackageRepositoryRequestResolver( $providers ),
			plugins: $plugins,
			themes: $themes,
			providers: $providers
		);
	}
}
