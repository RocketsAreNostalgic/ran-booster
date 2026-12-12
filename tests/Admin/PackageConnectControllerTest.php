<?php

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use RAN\Admin\PackageAdminController;
use RAN\Admin\PackagePagePresenter;
use RAN\Admin\PackageRepositoryRequestResolver;
use RAN\Dashboard;
use RAN\Deployment\DeploymentCoordinator;
use RAN\Deployment\DeploymentOutcome;
use RAN\PackageOperation;
use RAN\PackageOperationService;
use RAN\PackageRemoval\PackageRemovalService;
use RAN\RepositoryProvider\ArchiveRequest;
use RAN\RepositoryProvider\PreparedArchive;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\RepositoryDescriptor;
use RAN\RepositoryProvider\RepositoryLookupRequest;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\WordPress\WordPressUpdaterLock;
use WP_Error;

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
				'manage_options'  => true,
			),
			'plugins'      => array(),
			'checked'      => array(),
		);
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit lifecycle override.
	protected function tearDown(): void {
		unset( $GLOBALS['ran_booster_connect_controller'] );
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

			self::assertNull( PackageAdminController::connect_facts( 'plugin', $identifier ), $identifier );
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
		$operations  = new PackageOperationService(
			$plugins,
			$this->createStub( ThemeRepository::class ),
			$coordinator,
			( new \ReflectionClass( PackageRemovalService::class ) )->newInstanceWithoutConstructor(),
			$this->createStub( WordPressUpdaterLock::class )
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

	private function controller( string $head_commit, ?PackageOperationService $operations = null ): PackageAdminController {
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
			providers: $providers
		);
	}
}
