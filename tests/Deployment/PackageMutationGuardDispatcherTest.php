<?php
/**
 * Dispatcher tests for PackageMutationGuard refusals and HTTP status headers.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Deployment;

require_once dirname( __DIR__ ) . '/Support/WPError.php';
require_once __DIR__ . '/PackageMutationGuardWordPressFunctions.php';

use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Constraint\Callback;
use PHPUnit\Framework\TestCase;
use RAN\AbstractPackage;
use RAN\Admin\BulkPackageActionService;
use RAN\Admin\BulkPackageResult;
use RAN\Admin\ManagedPackageWebhookAuthorityResolver;
use RAN\Admin\PackageAdminController;
use RAN\Dashboard;
use RAN\Deployment\DeploymentCoordinator;
use RAN\Deployment\DeploymentPolicy;
use RAN\Dispatcher;
use RAN\ManagedRepository;
use RAN\PackageRepositoryRequestResolver;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\Secrets\SecretsFile;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\WordPress\WordPressUpdaterLock;
use WP_Error;

final class PackageMutationGuardDispatcherTest extends TestCase {

	/** @return array<string, array{string, list<string>}> */
	public static function package_action_capabilities(): array {
		return array(
			'install plugin'           => array( 'install-plugin', array( 'install_plugins' ) ),
			'install theme'            => array( 'install-theme', array( 'install_themes' ) ),
			'edit plugin'              => array( 'edit-plugin', array( 'update_plugins' ) ),
			'edit theme'               => array( 'edit-theme', array( 'update_themes' ) ),
			'update plugin'            => array( 'update-plugin', array( 'update_plugins' ) ),
			'update theme'             => array( 'update-theme', array( 'update_themes' ) ),
			'unlink plugin'            => array( 'unlink-plugin', array( 'update_plugins' ) ),
			'unlink theme'             => array( 'unlink-theme', array( 'update_themes' ) ),
			'unlink and delete plugin' => array( 'unlink-delete-plugin', array( 'update_plugins', 'delete_plugins', 'activate_plugins' ) ),
			'unlink and delete theme'  => array( 'unlink-delete-theme', array( 'update_themes', 'delete_themes' ) ),
		);
	}

	/** @return array<string, array{string, string, string}> */
	public static function bulk_action_capabilities(): array {
		return array(
			'bulk plugin update'       => array( 'bulk-plugin', 'queue-update', 'update_plugins' ),
			'bulk plugin activation'   => array( 'bulk-plugin', 'activate-plugins', 'activate_plugins' ),
			'bulk plugin deactivation' => array( 'bulk-plugin', 'deactivate-plugins', 'deactivate_plugins' ),
			'bulk theme update'        => array( 'bulk-theme', 'queue-update', 'update_themes' ),
		);
	}

	/** @return array<string, array{array<string, mixed>, non-empty-string}> */
	public static function non_post_routes(): array {
		return array(
			'package route' => array(
				array(
					'action' => 'update-plugin',
					'file'   => 'example/example.php',
				),
				'post_package_operation',
			),
			'bulk route'    => array(
				array(
					'action'      => 'bulk-plugin',
					'bulk_action' => 'activate-plugins',
					'identifiers' => array( 'example/example.php' ),
				),
				'bulk_package_redirect',
			),
		);
	}

	/** @return array<string, array{string, string, string, bool}> */
	public static function bulk_policy_journeys(): array {
		return array(
			'plugin native' => array( 'plugin', 'bulk-plugin', 'example/example.php', false ),
			'plugin htmx'   => array( 'plugin', 'bulk-plugin', 'example/example.php', true ),
			'theme native'  => array( 'theme', 'bulk-theme', 'example-theme', false ),
			'theme htmx'    => array( 'theme', 'bulk-theme', 'example-theme', true ),
		);
	}

	/** @return array<string, array{string, list<string>, string}> */
	public static function package_capability_denials(): array {
		$cases = array();
		foreach ( self::package_action_capabilities() as $label => list( $action, $capabilities ) ) {
			$cases[ $label ] = array( $action, array( 'manage_options', $capabilities[0] ), $capabilities[0] );
		}

		return array_merge(
			$cases,
			array(
				'plugin delete'     => array( 'unlink-delete-plugin', array( 'manage_options', 'update_plugins', 'delete_plugins' ), 'delete_plugins' ),
				'plugin activation' => array( 'unlink-delete-plugin', array( 'manage_options', 'update_plugins', 'delete_plugins', 'activate_plugins' ), 'activate_plugins' ),
				'theme delete'      => array( 'unlink-delete-theme', array( 'manage_options', 'update_themes', 'delete_themes' ), 'delete_themes' ),
			)
		);
	}

	/** @return array<string, array{string, string, string}> */
	public static function reinstall_nonce_actions(): array {
		return array(
			'plugin' => array( 'edit-plugin', 'update-plugin', 'update_plugins' ),
			'theme'  => array( 'edit-theme', 'update-theme', 'update_themes' ),
		);
	}

	/** @return array<string, array{bool}> */
	public static function package_transports(): array {
		return array(
			'native'   => array( false ),
			'enhanced' => array( true ),
		);
	}

	#[Before]
	protected function set_up(): void {
		$_POST                     = array();
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$GLOBALS['ran_booster_package_mutation_guard_multisite'] = false;
		$GLOBALS['ran_booster_test_capability_checks']           = array();
		$GLOBALS['ran_booster_test_nonce_checks']                = array();
		$GLOBALS['ran_booster_test_capabilities']                = array();
		$GLOBALS['ran_booster_test_nonce_valid']                 = true;
	}

	#[After]
	protected function tear_down(): void {
		$_POST = array();
		unset(
			$_SERVER['REQUEST_METHOD'],
			$_SERVER['HTTP_HX_REQUEST'],
			$GLOBALS['ran_booster_package_mutation_guard_multisite'],
			$GLOBALS['ran_booster_test_capability_checks'],
			$GLOBALS['ran_booster_test_nonce_checks'],
			$GLOBALS['ran_booster_test_capabilities'],
			$GLOBALS['ran_booster_test_nonce_valid']
		);
	}

	/**
	 * @param array<string, mixed> $payload
	 * @param non-empty-string     $blocked_method
	 */
	#[DataProvider( 'non_post_routes' )]
	public function test_route_rejects_a_non_post_request_before_authority_or_mutation( array $payload, string $blocked_method ): void {
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_POST['ran_booster']      = $payload;

		$this->dispatcher( $this->dashboard_never( $blocked_method ) )->dispatch_post_requests();

		self::assert_authority_checks( array(), array() );
	}

	public function test_controller_rejects_an_unknown_bulk_route_before_authority_or_request_parsing(): void {
		$controller = new PackageAdminController();
		$result     = $controller->manage_bulk(
			$this->createMock( Dashboard::class ),
			'bulk-plugin-unknown',
			array(
				'bulk_action' => new \stdClass(),
				'identifiers' => array( new \stdClass() ),
			),
			true
		);

		self::assertNull( $result );
		self::assert_authority_checks( array(), array() );
	}

	#[DataProvider( 'bulk_action_capabilities' )]
	public function test_bulk_routes_use_their_exact_capability_before_their_nonce( string $action, string $operation, string $capability ): void {
		$GLOBALS['ran_booster_test_nonce_valid'] = false;
		$_POST['ran_booster']                    = array(
			'action'      => $action,
			'bulk_action' => $operation,
			'identifiers' => array( 'example/example.php' ),
		);

		$exception = $this->dispatch_expecting_exception( $this->dispatcher( $this->dashboard_never( 'bulk_package_redirect' ) ), 'Expected the invalid bulk nonce to stop dispatch.' );

		self::assertSame( 'Invalid nonce.', $exception->getMessage() );
		self::assert_authority_checks( array( 'manage_options', $capability ), array( $action ) );
	}

	#[DataProvider( 'bulk_action_capabilities' )]
	public function test_bulk_routes_stop_before_nonce_without_their_exact_capability( string $action, string $operation, string $capability ): void {
		$GLOBALS['ran_booster_test_capabilities'][ $capability ] = false;
		$_POST['ran_booster']                                    = array(
			'action'      => $action,
			'bulk_action' => $operation,
			'identifiers' => array( 'example/example.php' ),
		);

		$exception = $this->dispatch_expecting_exception( $this->dispatcher( $this->dashboard_never( 'bulk_package_redirect' ) ), 'Expected the missing bulk capability to stop dispatch.' );

		self::assertStringContainsString( 'sufficient permissions', $exception->getMessage() );
		self::assert_authority_checks( array( 'manage_options', $capability ), array() );
	}

	#[DataProvider( 'bulk_policy_journeys' )]
	public function test_real_bulk_policy_journeys_keep_authority_mutation_readback_and_signed_transport_together(
		string $type,
		string $action,
		string $identifier,
		bool $htmx
	): void {
		if ( $htmx ) {
			$_SERVER['HTTP_HX_REQUEST'] = 'true';
			$_POST['_wpnonce']          = wp_create_nonce( $action );
		}
		$_POST['ran_booster'] = array(
			'action'          => $action,
			'bulk_action'     => 'policy-disabled',
			'identifiers'     => array( $identifier ),
			'adoption_tokens' => array( hash( 'sha256', $identifier ) => 'fixture:R_fixture:11111111-1111-4111-8111-111111111111' ),
		);
		$package              = new class( $identifier ) extends AbstractPackage {
			public function __construct( private readonly string $identifier = '' ) {
				$this->set_repository( new ManagedRepository( 'fixture', 'owner/repository', 'R_fixture', 'main' ) );
				$this->set_adoption_token( 'fixture:R_fixture:11111111-1111-4111-8111-111111111111' );
			}

			protected function runtime_slug(): string {
				return str_contains( $this->identifier, '/' ) ? dirname( $this->identifier ) : $this->identifier;
			}

			public function get_identifier(): string {
				return $this->identifier;
			}
		};

		list( $plugins, $themes ) = $this->bulk_policy_repositories( $type, $identifier, $package );
		$lock                     = $this->createMock( WordPressUpdaterLock::class );
		$lock->expects( self::once() )->method( 'acquire' )->willReturn( 'bulk-lock' );
		$lock->expects( self::once() )->method( 'release' )->with( 'bulk-lock' )->willReturn( true );

		$service    = new BulkPackageActionService( $plugins, $themes, new ProviderRegistry(), new SecretsFile( null, array() ), $this->createStub( DeploymentCoordinator::class ), $lock );
		$controller = new PackageAdminController( bulk_actions: $service );
		$dashboard  = $this->createMock( Dashboard::class );
		$dashboard->expects( self::once() )
			->method( 'bulk_package_redirect' )
			->with( $type, self::callback( static fn ( BulkPackageResult $result ): bool => 1 === $result->changed && 1 === $result->selected && '' === $result->error_code ) )
			->willReturnCallback( static fn ( string $actual_type, BulkPackageResult $result ): string => $controller->bulk_redirect( $actual_type, $result, array( 's' => 'preserved-filter' ) ) );

		$exception = $this->dispatch_expecting_exception( $this->redirect_capturing_dispatcher( $dashboard, $controller ), 'Expected the test redirect interceptor to stop dispatch.' );
		$target    = str_replace( 'redirect:', '', $exception->getMessage() );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Focused redirect-query assertion.
		parse_str( (string) parse_url( $target, PHP_URL_QUERY ), $query );
		self::assertSame( 'ran-booster-' . $type . 's', $query['page'] ?? null );
		self::assertSame( 'preserved-filter', $query['s'] ?? null );
		self::assertSame( '1', $query['ran_booster_bulk_changed'] ?? null );
		$nonce = $query['_ran_booster_bulk_notice_nonce'] ?? '';
		self::assertIsString( $nonce );
		self::assertStringStartsWith( 'nonce-for-', $nonce );

		self::assertSame( DeploymentPolicy::DISABLED, $package->get_deployment_policy() );
		self::assert_authority_checks( array( 'manage_options', 'plugin' === $type ? 'update_plugins' : 'update_themes' ), array( $action ) );
	}

	public function test_accepted_bulk_post_always_uses_signed_redirect_flow(): void {
		$_POST['ran_booster'] = array(
			'action'      => 'bulk-plugin',
			'bulk_action' => 'queue-update',
			'identifiers' => array( 'example/example.php' ),
		);
		$target               = 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&signed=bulk';
		$dashboard            = $this->createMock( Dashboard::class );
		$dashboard->expects( self::once() )
			->method( 'bulk_package_redirect' )
			->with( 'plugin', self::callback( static fn ( BulkPackageResult $result ): bool => 'unavailable' === $result->error_code && 'queue-update' === $result->operation ) )
			->willReturn( $target );

		$exception = $this->dispatch_expecting_exception( $this->redirect_capturing_dispatcher( $dashboard ), 'Expected the test redirect interceptor to stop dispatch.' );

		self::assertSame( 'redirect:' . $target, $exception->getMessage() );
	}

	public function test_multisite_blocks_install_before_an_invalid_provider_can_be_resolved(): void {
		$GLOBALS['ran_booster_package_mutation_guard_multisite'] = true;
		$_POST['ran_booster']                                    = array(
			'action'   => 'install-plugin',
			'provider' => 'not-registered',
		);

		$dashboard = $this->createMock( Dashboard::class );
		$dashboard->expects( self::once() )->method( 'add_failure_message' )->with( self::wp_error_with_code( 'ran_booster_unsupported_package_operation' ) );

		$this->dispatcher( $dashboard )->dispatch_post_requests();

		self::assertSame( array( 'install-plugin' ), $GLOBALS['ran_booster_test_nonce_checks'] );
	}

	public function test_exact_self_update_is_blocked_before_its_missing_repository_can_be_looked_up(): void {
		$_POST['ran_booster'] = array(
			'action' => 'update-plugin',
			'file'   => 'ran-booster/ran-booster.php',
		);

		$dashboard = $this->dashboard_never( 'post_package_operation' );
		$dashboard->expects( self::once() )->method( 'add_failure_message' )->with( self::wp_error_with_code( 'ran_booster_unsupported_package_operation' ) );

		$this->dispatcher( $dashboard )->dispatch_post_requests();
	}

	public function test_repository_resolution_warning_keeps_safe_failure_context_for_logging(): void {
		$_POST['ran_booster'] = array(
			'action'     => 'install-plugin',
			'provider'   => 'gh',
			'repository' => 'RocketsAreNostalgic/tnyGmaps',
		);

		$dashboard = $this->dashboard_never( 'post_package_operation' );
		$dashboard->expects( self::once() )
			->method( 'add_failure_message' )
			->with(
				self::wp_error_with_code( 'ran_booster_repository_error' ),
				self::isInstanceOf( \Throwable::class ),
				array(
					'operation' => 'install-plugin',
					'step'      => 'package_repository_resolve',
					'provider'  => 'gh',
				)
			);

		$this->dispatcher( $dashboard )->dispatch_post_requests();
	}

	/** @param list<string> $capabilities */
	#[DataProvider( 'package_action_capabilities' )]
	public function test_each_package_action_uses_its_exact_capability_and_nonce( string $action, array $capabilities ): void {
		$GLOBALS['ran_booster_test_nonce_valid'] = false;
		$is_target_action                        = ! in_array( $action, array( 'install-plugin', 'install-theme' ), true );
		$identifier                              = str_ends_with( $action, '-plugin' ) ? 'example/example.php' : 'example-theme';
		$_POST['ran_booster']                    = $is_target_action
			? array(
				'action' => $action,
				str_ends_with( $action, '-plugin' ) ? 'file' : 'stylesheet' => $identifier,
			)
			: array( 'action' => $action );

		$exception      = $this->dispatch_expecting_exception( $this->dispatcher( $this->dashboard_never( 'post_package_operation' ) ), 'Expected the invalid nonce to stop package dispatch.' );
		$expected_nonce = $is_target_action ? PackageAdminController::package_nonce_action( $action, $identifier ) : $action;

		self::assertSame( 'Invalid nonce.', $exception->getMessage() );
		self::assert_authority_checks( array( 'manage_options', ...$capabilities ), array( $expected_nonce ) );
	}

	/** @param list<string> $expected_checks */
	#[DataProvider( 'package_capability_denials' )]
	public function test_package_actions_fail_before_nonce_without_each_required_capability(
		string $action,
		array $expected_checks,
		string $denied_capability
	): void {
		$GLOBALS['ran_booster_test_capabilities'][ $denied_capability ] = false;
		$_POST['ran_booster'] = array( 'action' => $action );

		$exception = $this->dispatch_expecting_exception( $this->dispatcher( $this->dashboard_never( 'post_package_operation' ) ), 'Expected the missing capability to stop package dispatch.' );

		self::assertStringContainsString( 'sufficient permissions', $exception->getMessage() );
		self::assert_authority_checks( $expected_checks, array() );
	}

	#[DataProvider( 'reinstall_nonce_actions' )]
	public function test_reinstall_after_save_requires_both_edit_and_update_nonces_before_mutation(
		string $action,
		string $update_action,
		string $capability
	): void {
		$identifier           = 'edit-plugin' === $action ? 'example/example.php' : 'example-theme';
		$_POST['ran_booster'] = array(
			'action'               => $action,
			'edit-plugin' === $action ? 'file' : 'stylesheet' => $identifier,
			'reinstall_after_save' => '1',
		);

		$exception = $this->dispatch_expecting_exception( $this->dispatcher( $this->dashboard_never( 'post_package_operation' ) ), 'Expected the missing reinstall nonce to stop package dispatch.' );

		self::assertSame( 'Invalid nonce.', $exception->getMessage() );
		self::assert_authority_checks(
			array( 'manage_options', $capability ),
			array( PackageAdminController::package_nonce_action( $action, $identifier ), PackageAdminController::package_nonce_action( $update_action, $identifier ) )
		);
	}

	public function test_unknown_package_action_does_not_enter_an_authorization_or_mutation_route(): void {
		$_POST['ran_booster'] = array( 'action' => 'remove-plugin' );

		$this->dispatcher( $this->dashboard_never( 'post_package_operation' ) )->dispatch_post_requests();

		self::assert_authority_checks( array(), array() );
	}

	#[DataProvider( 'package_transports' )]
	public function test_successful_package_operation_uses_the_same_signed_dashboard_target_for_native_and_htmx( bool $htmx ): void {
		$input = array(
			'action' => 'update-plugin',
			'file'   => 'example/example.php',
		);
		if ( $htmx ) {
			$_SERVER['HTTP_HX_REQUEST'] = 'true';
			$_POST['_wpnonce']          = wp_create_nonce( PackageAdminController::package_nonce_action( 'update-plugin', 'example/example.php' ) );
		}
		$_POST['ran_booster'] = $input;
		$target               = 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&signed=1';
		$dashboard            = $this->createMock( Dashboard::class );
		$dashboard->expects( self::once() )->method( 'post_package_operation' )->with( 'update-plugin', $input )->willReturn( $target );

		$exception = $this->dispatch_expecting_exception( $this->redirect_capturing_dispatcher( $dashboard ), 'Expected the test redirect interceptor to stop dispatch.' );

		self::assertSame( 'redirect:' . $target, $exception->getMessage() );
	}

	public function test_failed_package_operation_does_not_redirect(): void {
		$_POST['ran_booster'] = array(
			'action'     => 'update-theme',
			'stylesheet' => 'example',
		);
		$dashboard            = $this->createMock( Dashboard::class );
		$dashboard->expects( self::once() )->method( 'post_package_operation' )->willReturn( false );

		$this->redirect_capturing_dispatcher( $dashboard )->dispatch_post_requests();

		self::assertSame( array( 'manage_options', 'update_themes' ), $GLOBALS['ran_booster_test_capability_checks'] );
	}

	/**
	 * @param list<string> $capabilities
	 * @param list<string> $nonces
	 */
	private static function assert_authority_checks( array $capabilities, array $nonces ): void {
		self::assertSame( $capabilities, $GLOBALS['ran_booster_test_capability_checks'] );
		self::assertSame( $nonces, $GLOBALS['ran_booster_test_nonce_checks'] );
	}

	/** @return Callback<mixed> */
	private static function wp_error_with_code( string $code ): Callback {
		return self::callback( static fn ( mixed $message ): bool => $message instanceof WP_Error && $code === $message->get_error_code() );
	}

	/**
	 * @param non-empty-string $method
	 * @return Dashboard&\PHPUnit\Framework\MockObject\MockObject
	 */
	private function dashboard_never( string $method ): Dashboard {
		$dashboard = $this->createMock( Dashboard::class );
		$dashboard->expects( self::never() )->method( $method );

		return $dashboard;
	}

	/** @return array{PluginRepository, ThemeRepository} */
	private function bulk_policy_repositories( string $type, string $identifier, AbstractPackage $package ): array {
		$plugins      = $this->createMock( PluginRepository::class );
		$themes       = $this->createMock( ThemeRepository::class );
		$is_plugin    = 'plugin' === $type;
		$active       = $is_plugin ? $plugins : $themes;
		$inactive     = $is_plugin ? $themes : $plugins;
		$apply_policy = static function ( array $snapshots, DeploymentPolicy $policy ) use ( $package ): array {
			$package->set_deployment_policy( $policy );

			return array(
				'selected'  => count( $snapshots ),
				'changed'   => count( $snapshots ),
				'unchanged' => 0,
			);
		};

		$active->expects( self::once() )->method( $is_plugin ? 'booster_plugin_from_file' : 'booster_theme_from_stylesheet' )->with( $identifier )->willReturn( $package );
		$active->expects( self::once() )
			->method( $is_plugin ? 'set_plugin_deployment_policies' : 'set_theme_deployment_policies' )
			->with( self::callback( static fn ( array $snapshots ): bool => ( $snapshots[0]['package'] ?? null ) === $identifier ), DeploymentPolicy::DISABLED )
			->willReturnCallback( $apply_policy );
		$inactive->expects( self::never() )->method( $is_plugin ? 'set_theme_deployment_policies' : 'set_plugin_deployment_policies' );

		return array( $plugins, $themes );
	}

	private function dispatch_expecting_exception( Dispatcher $dispatcher, string $failure_message ): \RuntimeException {
		try {
			$dispatcher->dispatch_post_requests();
		} catch ( \RuntimeException $exception ) {
			return $exception;
		}

		self::fail( $failure_message );
	}

	private function dispatcher( Dashboard $dashboard ): Dispatcher {
		return new Dispatcher( ...$this->dispatcher_args( $dashboard ) );
	}

	private function redirect_capturing_dispatcher( Dashboard $dashboard, ?PackageAdminController $package_admin = null ): Dispatcher {
		return new class( ...$this->dispatcher_args( $dashboard, $package_admin ) ) extends Dispatcher {
			protected function redirect_to( string $url ): never {
				// Test-only interception preserves the exact redirect target.
				throw new \RuntimeException( 'redirect:' . $url );
			}
		};
	}

	/** @return array{Dashboard, ProviderRegistry, SecretsFile, ManagedPackageWebhookAuthorityResolver, PackageAdminController, WordPressUpdaterLock} */
	private function dispatcher_args( Dashboard $dashboard, ?PackageAdminController $package_admin = null ): array {
		$providers = new ProviderRegistry();
		$plugins   = $this->createStub( PluginRepository::class );
		$themes    = $this->createStub( ThemeRepository::class );

		return array(
			$dashboard,
			$providers,
			new SecretsFile( null, array() ),
			new ManagedPackageWebhookAuthorityResolver( $plugins, $themes ),
			$package_admin ?? new PackageAdminController( repositories: new PackageRepositoryRequestResolver( $providers ), plugins: $plugins, themes: $themes, providers: $providers ),
			$this->createStub( WordPressUpdaterLock::class ),
		);
	}
}
