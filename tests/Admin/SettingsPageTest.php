<?php
/**
 * Settings POST dispatch, capability/nonce/route-shape gates, Core update check failure path, and source-policy tests.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\TestCase;
use RAN\Admin\Feedback\FeedbackFlash;
use RAN\Admin\GitHubVisibility;
use RAN\Admin\ManagedPackageWebhookAuthorityResolver;
use RAN\Admin\PackageAdminController;
use RAN\Admin\ProviderSettingsPresenter;
use RAN\Booster;
use RAN\Dashboard;
use RAN\Dispatcher;
use RAN\PackageRepositoryRequestResolver;
use RAN\Plugin;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\Secrets\SecretsFile;
use RAN\Secrets\SecretsStorageProvisioner;
use RAN\Secrets\SecretsStorageProvisioningResult;
use RAN\Settings\GeneralPreferenceStore;
use RAN\Storage\CredentialUsageReader;
use RAN\Storage\Database;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\Tests\Support\DomXPathTrait;
use RAN\Troubleshooting\LocalTroubleshootingService;
use RAN\Troubleshooting\TroubleshootingService;
use RAN\WordPress\WordPressUpdaterLock;
use ReflectionProperty;

require_once dirname( __DIR__ ) . '/Support/PackageSourceGateWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Settings/GeneralPreferenceStoreWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

/** Server-side Settings POST dispatch, capability/nonce/route-shape, and source-policy guard contracts. */
final class SettingsPageTest extends TestCase {
	use DomXPathTrait;

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit lifecycle override.
	protected function setUp(): void {
		$_GET                                     = array( 'page' => 'ran-booster-settings' );
		$_POST                                    = array();
		$_SERVER['REQUEST_METHOD']                = 'POST';
		$GLOBALS['ran_booster_test_capabilities'] = array(
			'manage_options' => true,
			'update_plugins' => true,
			'update_themes'  => true,
		);
		$GLOBALS['ran_booster_test_nonce_valid']  = true;
		$GLOBALS['ran_booster_test_nonce_checks'] = array();
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit lifecycle override.
	protected function tearDown(): void {
		$_GET  = array();
		$_POST = array();
		unset(
			$_SERVER['REQUEST_METHOD'],
			$_SERVER['HTTP_HX_REQUEST'],
			$GLOBALS['ran_booster_test_capabilities'],
			$GLOBALS['ran_booster_test_nonce_valid'],
			$GLOBALS['ran_booster_test_nonce_checks'],
			$GLOBALS['ran_booster_test_capability_checks'],
			$GLOBALS['ran_booster_feedback_test'],
			$GLOBALS['ran_booster_package_mutation_guard_file_mods'],
			$GLOBALS['ran_booster_diagnostic_policy_allowed'],
			$GLOBALS['ran_booster_test_environment_type'],
			$GLOBALS['ran_booster_package_view_multisite']
		);
	}

	public function test_check_core_updates_gates_capabilities_nonce_and_real_failure_path(): void {
		$GLOBALS['ran_booster_feedback_test'] = array(
			'user' => 1,
			'blog' => 1,
			'caps' => array( 'manage_options' ),
			'meta' => array(),
		);
		$_POST['ran_booster']                 = array( 'action' => 'check-core-updates' );

		foreach ( array( array( true, false ), array( false, true ) ) as list( $manage, $update ) ) {
			$GLOBALS['ran_booster_test_capabilities'] = array(
				'manage_options' => $manage,
				'update_plugins' => $update,
			);
			$denied                                   = $this->createMock( Dashboard::class );
			$denied->expects( self::never() )->method( 'post_check_core_updates' );
			$this->assert_dispatch_dies( $denied, 'You cannot perform this Settings action.' );
		}

		$GLOBALS['ran_booster_test_capabilities'] = array(
			'manage_options' => true,
			'update_plugins' => true,
		);
		$dashboard                                = $this->createMock( Dashboard::class );
		$dashboard->expects( self::once() )->method( 'post_check_core_updates' )->willReturn( true );
		$dashboard->expects( self::never() )->method( 'post_save_general_settings' );
		self::assertSame( 'redirect:https://example.test/wp-admin/admin.php?page=ran-booster-settings#ran-booster-general-self_update_discovery', $this->capture_response( $dashboard ) );
		self::assertSame( array( 'ran-booster-check-core-updates' ), $GLOBALS['ran_booster_test_nonce_checks'] );
		self::assertSame( array( 'core_updates_checked' ), $GLOBALS['ran_booster_feedback_test']['meta'][1][ FeedbackFlash::USER_META_KEY ]['codes'] ?? null );

		// Real-dashboard failure returns without redirecting, queues no success flash, and renders inline error.
		$GLOBALS['ran_booster_feedback_test']['meta'] = array();
		$real_dashboard                               = $this->dash();
		$this->dispatcher( $real_dashboard, true )->dispatch_post_requests();
		self::assertSame( array(), $GLOBALS['ran_booster_feedback_test']['meta'] );

		$settings_data = $real_dashboard->get_settings()['data'];
		self::assertArrayHasKey( 'core_update_check_error', $settings_data );
		self::assertIsString( $settings_data['core_update_check_error'] );
		$view = self::general_view_xpath( $settings_data );
		self::assertSame( 1.0, $view->evaluate( 'count(//*[@id="ran-booster-check-core-updates-error" and @data-feedback-key="core_updates_check_failed" and @role="alert"])' ) );
		self::assertSame( 0.0, $view->evaluate( 'count(//*[@id="ran-booster-general-error"])' ) );
	}

	public function test_general_save_enforces_route_shape_htmx_nonce_and_capability_refusal(): void {
		$dashboard = $this->createMock( Dashboard::class );
		$dashboard->expects( self::never() )->method( 'post_save_general_settings' );
		$_POST['ran_booster'] = array(
			'action'      => 'save-general-settings',
			'token'       => 'tok',
			'preferences' => array(),
			'extra'       => 'forbidden',
		);
		$this->assert_dispatch_dies( $dashboard, 'Invalid Settings request', true );
		self::assertSame( array( 'ran-booster-save-general-settings' ), $GLOBALS['ran_booster_test_nonce_checks'] );

		$_GET['page']         = 'ran-booster';
		$_POST['ran_booster'] = array(
			'action'      => 'save-general-settings',
			'token'       => 'tok',
			'preferences' => array(),
		);
		$this->assert_dispatch_dies( $dashboard, 'Invalid Settings request', true );
		$_GET['page'] = 'ran-booster-settings';

		$_SERVER['HTTP_HX_REQUEST'] = 'true';
		$_POST['_wpnonce']          = wp_create_nonce( 'ran-booster-save-general-settings' );
		$_POST['ran_booster']       = array(
			'action'      => 'save-general-settings',
			'scope'       => 'deployment_failure_emails',
			'token'       => 'tok',
			'preferences' => array( 'deployment_failure_emails' => '0' ),
		);
		foreach ( array( true, false ) as $saved ) {
			$htmx_dash = $this->createMock( Dashboard::class );
			$htmx_dash->expects( self::once() )->method( 'post_save_general_settings' )->willReturn( $saved );
			self::assertSame( $saved ? 'htmx:1' : 'htmx:0', $this->capture_response( $htmx_dash ) );
		}

		$GLOBALS['ran_booster_test_nonce_checks'] = array();
		$_POST['_wpnonce']                        = 'expired-nonce';
		$_POST['ran_booster']['scope']            = 'numeric';
		$expired_dash                             = $this->createMock( Dashboard::class );
		$expired_dash->expects( self::never() )->method( 'post_save_general_settings' );
		$expired_dash->expects( self::once() )->method( 'record_general_settings_failure' )->with( 'numeric', 'Your session expired. Reload the page and try again.' );
		self::assertSame( 'htmx:0', $this->capture_response( $expired_dash ) );
		self::assertSame( array(), $GLOBALS['ran_booster_test_nonce_checks'] );

		$GLOBALS['ran_booster_test_capabilities'] = array( 'manage_options' => false );
		$this->assert_dispatch_dies( $this->createStub( Dashboard::class ), 'You cannot perform this Settings action.', false, true );
	}

	public function test_source_policy_scopes_require_update_caps_and_file_mods_while_other_settings_save(): void {
		$cases         = array(
			array( 'branch_sources', array( true, false, true ), false, 'You cannot perform this Settings action.' ),
			array( 'branch_sources', array( true, true, false ), false, 'You cannot perform this Settings action.' ),
			array( 'branch_sources', array( true, true, true ), true, 'This site does not allow file changes, so Booster cannot change branch sources.' ),
			array( 'mutable_release_auto_updates', array( true, false, true ), false, 'You cannot perform this Settings action.' ),
			array( 'mutable_release_auto_updates', array( true, true, false ), false, 'You cannot perform this Settings action.' ),
			array( 'mutable_release_auto_updates', array( true, true, true ), true, 'This site does not allow file changes, so Booster cannot change automatic updates for mutable releases.' ),
		);
		$previous_wpdb = $GLOBALS['wpdb'] ?? null;
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Controlled empty option fixture.
		$GLOBALS['wpdb'] = new class() {
			public string $options    = 'wp_options';
			public string $last_error = '';
			public function prepare( string $sql, mixed ...$arguments ): string {
				unset( $arguments );
				return $sql;
			}
			public function get_var(): null {
				return null;
			}
		};
		try {
			$GLOBALS['ran_booster_test_environment_type'] = 'production';
			foreach ( $cases as list( $scope, $cap_flags, $file_mods_disabled, $expected_die ) ) {
				$GLOBALS['ran_booster_test_capabilities']                = array(
					'manage_options' => $cap_flags[0],
					'update_plugins' => $cap_flags[1],
					'update_themes'  => $cap_flags[2],
				);
				$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = ! $file_mods_disabled;
				$GLOBALS['ran_booster_diagnostic_policy_allowed']        = ! $file_mods_disabled;
				$payload = array(
					'action'      => 'save-general-settings',
					'scope'       => $scope,
					'token'       => 'tok',
					'preferences' => array( $scope => '1' ),
				);
				$mock    = $this->createMock( Dashboard::class );
				$mock->expects( self::never() )->method( 'post_save_general_settings' );
				$_POST['ran_booster'] = $payload;
				$this->assert_dispatch_dies( $mock, $expected_die );

				$real_dash = $this->dash();
				( new ReflectionProperty( Dashboard::class, 'github_visibility' ) )->setValue( $real_dash, new GitHubVisibility( new GeneralPreferenceStore(), null, new \stdClass() ) );
				self::assertFalse( $real_dash->post_save_general_settings( $payload ), $scope );
				$feedback = (string) ( $real_dash->get_settings()['data']['general_feedback'] ?? '' );
				self::assertStringContainsString( $file_mods_disabled ? 'does not allow file changes' : 'sufficient permissions', $feedback, $scope );
				if ( 'branch_sources' === $scope ) {
					$html = $real_dash->render_general_settings_region( false, $scope );
					self::assertMatchesRegularExpression( '/<input id="ran-booster-branch-sources" [^>]*disabled="disabled"/', $html );
					self::assertMatchesRegularExpression( '/<button id="ran-booster-save-branch_sources" [^>]*disabled="disabled"/', $html );
					self::assertStringNotContainsString( 'name="ran_booster[preferences][branch_sources]" value="0"', $html );
				}

				$other = $this->createMock( Dashboard::class );
				$other->expects( self::once() )->method( 'post_save_general_settings' )->willReturn( true );
				$_POST['ran_booster'] = array(
					'action'      => 'save-general-settings',
					'scope'       => 'deployment_failure_emails',
					'token'       => 'tok',
					'preferences' => array( 'deployment_failure_emails' => '0' ),
				);
				self::assertStringContainsString( 'general_saved=1', $this->capture_response( $other ) );
			}
		} finally {
			if ( null === $previous_wpdb ) {
				unset( $GLOBALS['wpdb'] );
			} else {
				$GLOBALS['wpdb'] = $previous_wpdb; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore prior test double.
			}
		}
	}

	/** @param list<Plugin>|PluginRepository $plugins */
	public static function make_dashboard( SecretsFile $secrets, Database $database, Booster $booster, ?SecretsStorageProvisioner $storage = null, array|PluginRepository $plugins = array() ): Dashboard {
		$plugin_rep = $plugins instanceof PluginRepository ? $plugins : new class( $plugins ) extends PluginRepository {
			/** @param list<Plugin> $packages */
			public function __construct( private array $packages ) {}
			public function all_booster_plugins(): array {
				return $this->packages; }
		};
		$theme_rep  = new class() extends ThemeRepository {
			public function __construct() {}
			public function all_booster_themes(): array {
				return array(); }
		};
		return new class( $database, $plugin_rep, $booster, $theme_rep, new ProviderSettingsPresenter( new ProviderRegistry(), $secrets, new CredentialUsageReader() ), new TroubleshootingService( new LocalTroubleshootingService( $secrets ), new ProviderRegistry() ), secrets_storage: $storage, general_preferences: new GeneralPreferenceStore() ) extends Dashboard {
			/**
			 * @param array<string, mixed> $data
			 * @return array{view:string,data:array<string,mixed>}
			 */
			protected function render( string $view, array $data = array() ): array {
				return array(
					'view' => $view,
					'data' => $data,
				);
			}
		};
	}

	public static function make_dispatcher( Dashboard $dashboard, PluginRepository $plugins, ThemeRepository $themes, WordPressUpdaterLock $lock, bool $enhanced = false ): Dispatcher {
		$providers = new ProviderRegistry();
		$args      = array( $dashboard, $providers, new SecretsFile( null, array() ), new ManagedPackageWebhookAuthorityResolver( $plugins, $themes ), new PackageAdminController( repositories: new PackageRepositoryRequestResolver( $providers ), plugins: $plugins, themes: $themes, providers: $providers ), $lock );
		return ! $enhanced ? new Dispatcher( ...$args ) : new class( ...$args ) extends Dispatcher {
			protected function redirect_to( string $url ): never {
				throw new \DomainException( 'redirect:' . $url ); }
			protected function respond_to_htmx_general_settings( bool $saved ): never {
				throw new \DomainException( $saved ? 'htmx:1' : 'htmx:0' ); }
		};
	}

	/** @param array<string, mixed> $bindings */
	public static function general_view_xpath( array $bindings ): \DOMXPath {
		$general_settings         = $bindings['general_settings'] ?? array();
		$general_tokens           = $bindings['general_tokens'] ?? array();
		$general_scope            = $bindings['general_scope'] ?? 'all';
		$general_token            = $bindings['general_token'] ?? 'token';
		$general_saved            = $bindings['general_saved'] ?? false;
		$general_feedback         = $bindings['general_feedback'] ?? null;
		$general_errors           = $bindings['general_errors'] ?? array();
		$general_attempted        = $bindings['general_attempted'] ?? array();
		$general_failed_scope     = $bindings['general_failed_scope'] ?? null;
		$general_save_succeeded   = $bindings['general_save_succeeded'] ?? null;
		$general_save_level_error = $bindings['general_save_level_error'] ?? false;
		$github_visibility        = $bindings['github_visibility'] ?? array(
			'eligible' => true,
			'hidden'   => false,
			'reason'   => '',
		);
		$core_update_status       = $bindings['core_update_status'] ?? array();
		$core_update_check_error  = $bindings['core_update_check_error'] ?? null;
		$check_available          = $bindings['check_available'] ?? false;
		$native_update_url        = $bindings['native_update_url'] ?? null;
		$development_site         = $bindings['development_site'] ?? false;
		$site_address             = $bindings['site_address'] ?? 'example.com/wp';
		$paused_counts            = $bindings['paused_counts'] ?? array();
		if ( array_key_exists( 'branch_sources_editable', $bindings ) ) {
			$branch_sources_editable = $bindings['branch_sources_editable'];
		}
		if ( array_key_exists( 'branch_sources_lock_reason', $bindings ) ) {
			$branch_sources_lock_reason = $bindings['branch_sources_lock_reason'];
		}
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/settings-general.php';
		return self::xpath_of( (string) ob_get_clean() );
	}

	public static function xpath_of( string $html ): \DOMXPath {
		return self::dom_xpath( $html );
	}

	/** @param list<Plugin>|PluginRepository $plugins */
	private function dash( ?SecretsStorageProvisioner $storage = null, array|PluginRepository $plugins = array() ): Dashboard {
		if ( null === $storage ) {
			$storage = $this->createStub( SecretsStorageProvisioner::class );
			$storage->method( 'status' )->willReturn( SecretsStorageProvisioningResult::unsupported( 'unused', 'Unused.' ) );
			$storage->method( 'recovery_state' )->willReturn( null );
		}
		return self::make_dashboard( $this->createStub( SecretsFile::class ), $this->createStub( Database::class ), $this->createStub( Booster::class ), $storage, $plugins );
	}

	private function assert_dispatch_dies( Dashboard $dashboard, string $expected, bool $substring = false, bool $enhanced = false ): void {
		$caught = null;
		try {
			$this->dispatcher( $dashboard, $enhanced )->dispatch_post_requests();
		} catch ( \RuntimeException $error ) {
			$caught = $error;
		}
		self::assertInstanceOf( \RuntimeException::class, $caught, 'Expected wp_die: ' . $expected );
		if ( $substring ) {
			self::assertStringContainsString( $expected, $caught->getMessage() );
		} else {
			self::assertSame( $expected, $caught->getMessage() );
		}
	}

	private function capture_response( Dashboard $dashboard ): string {
		try {
			$this->dispatcher( $dashboard, true )->dispatch_post_requests();
			self::fail( 'Expected terminating response.' );
		} catch ( \DomainException $response ) {
			return $response->getMessage();
		}
	}

	private function dispatcher( Dashboard $dashboard, bool $enhanced = false ): Dispatcher {
		return self::make_dispatcher( $dashboard, $this->createStub( PluginRepository::class ), $this->createStub( ThemeRepository::class ), $this->createStub( WordPressUpdaterLock::class ), $enhanced );
	}
}
