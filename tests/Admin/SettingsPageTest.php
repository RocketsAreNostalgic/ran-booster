<?php
/**
 * Settings POST dispatch, capability/nonce/route-shape gates, save logging, storage cache, and paused-count tests.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\Attributes\{PreserveGlobalState, RunInSeparateProcess};
use PHPUnit\Framework\TestCase;
use RAN\{Booster, Dashboard, Dispatcher, PackageRepositoryRequestResolver, Plugin};
use RAN\Admin\{GitHubVisibility, ManagedPackageWebhookAuthorityResolver, PackageAdminController, ProviderSettingsPresenter};
use RAN\Admin\Feedback\FeedbackFlash;
use RAN\Deployment\{DeploymentPolicy, PackageSourceGate};
use RAN\Logging\{BoosterLogger, TemporaryDebugCapture};
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\Secrets\{SecretsFile, SecretsStorageProvisioner, SecretsStorageProvisioningResult};
use RAN\Settings\GeneralPreferenceStore;
use RAN\Storage\{CredentialUsageReader, Database, PluginRepository, ThemeRepository};
use RAN\Troubleshooting\{LocalTroubleshootingService, TroubleshootingService};
use RAN\WordPress\WordPressUpdaterLock;
use ReflectionProperty;

require_once dirname( __DIR__ ) . '/Support/PackageSourceGateWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Settings/GeneralPreferenceStoreWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

final class SettingsPageTest extends TestCase {

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit lifecycle override.
	protected function setUp(): void {
		$_GET                                     = array( 'page' => 'ran-booster-settings' );
		$_POST                                    = array();
		$_SERVER['REQUEST_METHOD']                = 'POST';
		$GLOBALS['ran_booster_test_capabilities'] = array_fill_keys( array( 'manage_options', 'update_plugins', 'update_themes' ), true );
		$GLOBALS['ran_booster_test_nonce_valid']  = true;
		$GLOBALS['ran_booster_test_nonce_checks'] = array();
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit lifecycle override.
	protected function tearDown(): void {
		$_GET  = array();
		$_POST = array();
		unset( $_SERVER['REQUEST_METHOD'], $_SERVER['HTTP_HX_REQUEST'], $GLOBALS['ran_booster_test_capabilities'], $GLOBALS['ran_booster_test_nonce_valid'], $GLOBALS['ran_booster_test_nonce_checks'], $GLOBALS['ran_booster_test_capability_checks'], $GLOBALS['ran_booster_feedback_test'], $GLOBALS['ran_booster_package_mutation_guard_file_mods'], $GLOBALS['ran_booster_diagnostic_policy_allowed'], $GLOBALS['ran_booster_test_environment_type'], $GLOBALS['ran_booster_package_view_multisite'] );
	}

	public function test_check_core_updates_gates_capabilities_and_purpose_nonce(): void {
		$GLOBALS['ran_booster_feedback_test'] = array_combine( array( 'user', 'blog', 'caps', 'meta' ), array( 1, 1, array( 'manage_options' ), array() ) );
		$_POST['ran_booster']                 = array( 'action' => 'check-core-updates' );

		foreach ( array( array( true, false ), array( false, true ) ) as list( $manage, $update ) ) {
			$GLOBALS['ran_booster_test_capabilities'] = array_combine( array( 'manage_options', 'update_plugins' ), array( $manage, $update ) );
			$denied                                   = $this->createMock( Dashboard::class );
			$denied->expects( self::never() )->method( 'post_check_core_updates' );
			$this->assert_dispatch_dies( $denied, 'You cannot perform this Settings action.' );
		}

		$GLOBALS['ran_booster_test_capabilities'] = array_fill_keys( array( 'manage_options', 'update_plugins' ), true );
		$dashboard                                = $this->createMock( Dashboard::class );
		$dashboard->expects( self::once() )->method( 'post_check_core_updates' )->willReturn( true );
		$dashboard->expects( self::never() )->method( 'post_save_general_settings' );
		self::assertSame( 'redirect:https://example.test/wp-admin/admin.php?page=ran-booster-settings#ran-booster-general-self_update_discovery', $this->capture_response( $dashboard ) );
		self::assertSame( array( 'ran-booster-check-core-updates' ), $GLOBALS['ran_booster_test_nonce_checks'] );
		self::assertSame( array( 'core_updates_checked' ), $GLOBALS['ran_booster_feedback_test']['meta'][1][ FeedbackFlash::USER_META_KEY ]['codes'] ?? null );
	}

	public function test_general_save_enforces_route_shape_htmx_nonce_and_capability_refusal(): void {
		$dashboard = $this->createMock( Dashboard::class );
		$dashboard->expects( self::never() )->method( 'post_save_general_settings' );
		$_POST['ran_booster'] = array_combine( array( 'action', 'token', 'preferences', 'extra' ), array( 'save-general-settings', 'tok', array(), 'forbidden' ) );
		$this->assert_dispatch_dies( $dashboard, 'Invalid Settings request', true );
		self::assertSame( array( 'ran-booster-save-general-settings' ), $GLOBALS['ran_booster_test_nonce_checks'] );

		$_GET['page']         = 'ran-booster';
		$_POST['ran_booster'] = array_combine( array( 'action', 'token', 'preferences' ), array( 'save-general-settings', 'tok', array() ) );
		$this->assert_dispatch_dies( $dashboard, 'Invalid Settings request', true );
		$_GET['page'] = 'ran-booster-settings';

		$_SERVER['HTTP_HX_REQUEST'] = 'true';
		$_POST['_wpnonce']          = wp_create_nonce( 'ran-booster-save-general-settings' );
		$_POST['ran_booster']       = array_combine( array( 'action', 'scope', 'token', 'preferences' ), array( 'save-general-settings', 'deployment_failure_emails', 'tok', array( 'deployment_failure_emails' => '0' ) ) );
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
			array( 'branch_sources', array( true, false, true ), false, 'You cannot perform this Settings action.', 'Changing branch sources requires permission to update plugins and themes.' ),
			array( 'branch_sources', array( true, true, false ), false, 'You cannot perform this Settings action.', 'Changing branch sources requires permission to update plugins and themes.' ),
			array( 'branch_sources', array( true, true, true ), true, 'This site does not allow file changes, so Booster cannot change branch sources.', 'This site does not allow file changes, so branch sources cannot be changed here.' ),
			array( 'mutable_release_auto_updates', array( true, false, true ), false, 'You cannot perform this Settings action.', '' ),
			array( 'mutable_release_auto_updates', array( true, true, false ), false, 'You cannot perform this Settings action.', '' ),
			array( 'mutable_release_auto_updates', array( true, true, true ), true, 'This site does not allow file changes, so Booster cannot change automatic updates for mutable releases.', '' ),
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
			foreach ( $cases as list( $scope, $cap_flags, $file_mods_disabled, $expected_die, $expected_text ) ) {
				$GLOBALS['ran_booster_test_capabilities']                = array_combine( array( 'manage_options', 'update_plugins', 'update_themes' ), $cap_flags );
				$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = ! $file_mods_disabled;
				$GLOBALS['ran_booster_diagnostic_policy_allowed']        = ! $file_mods_disabled;
				$payload = array_combine( array( 'action', 'scope', 'token', 'preferences' ), array( 'save-general-settings', $scope, 'tok', array( $scope => '1' ) ) );
				$mock    = $this->createMock( Dashboard::class );
				$mock->expects( self::never() )->method( 'post_save_general_settings' );
				$_POST['ran_booster'] = $payload;
				$this->assert_dispatch_dies( $mock, $expected_die );

				$real_dash = $this->dash();
				( new ReflectionProperty( Dashboard::class, 'github_visibility' ) )->setValue( $real_dash, new GitHubVisibility( new GeneralPreferenceStore(), null, new \stdClass() ) );
				self::assertFalse( $real_dash->post_save_general_settings( $payload ), $scope );
				$feedback = (string) ( $real_dash->get_settings()['data']['general_feedback'] ?? '' );
				self::assertStringContainsString( $file_mods_disabled ? 'does not allow file changes' : 'sufficient permissions', $feedback, $scope );
				if ( '' !== $expected_text ) {
					$html = $real_dash->render_general_settings_region( false, $scope );
					self::assertMatchesRegularExpression( '/<input id="ran-booster-branch-sources" [^>]*disabled="disabled"/', $html );
					self::assertMatchesRegularExpression( '/<button id="ran-booster-save-branch_sources" [^>]*disabled="disabled"/', $html );
					self::assertStringNotContainsString( 'name="ran_booster[preferences][branch_sources]" value="0"', $html );
					self::assertStringContainsString( $expected_text, $html );
				}

				$other = $this->createMock( Dashboard::class );
				$other->expects( self::once() )->method( 'post_save_general_settings' )->willReturn( true );
				$_POST['ran_booster'] = array_combine( array( 'action', 'scope', 'token', 'preferences' ), array( 'save-general-settings', 'deployment_failure_emails', 'tok', array( 'deployment_failure_emails' => '0' ) ) );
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

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_native_redirect_single_and_multisite_and_save_logging_and_pause_clear_warning(): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		$_POST['ran_booster'] = array_combine( array( 'action', 'token', 'preferences' ), array( 'save-general-settings', 'tok', array() ) );
		foreach ( array(
			false => 'redirect:https://example.test/wp-admin/admin.php?page=ran-booster-settings&general_saved=1#ran-booster-general-heading',
			true  => 'redirect:https://example.test/wp-admin/network/admin.php?page=ran-booster-settings&general_saved=1#ran-booster-general-heading',
		) as $is_multisite => $expected ) {
			$GLOBALS['ran_booster_package_view_multisite'] = (bool) $is_multisite;
			$mock = $this->createMock( Dashboard::class );
			$mock->expects( self::once() )->method( 'post_save_general_settings' )->willReturn( true );
			self::assertSame( $expected, $this->capture_response( $mock ) );
		}

		$directory = sys_get_temp_dir() . '/ran-booster-settings-log-' . bin2hex( random_bytes( 8 ) );
		self::assertTrue( mkdir( $directory, 0700 ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated capture fixture.
		$capture = new TemporaryDebugCapture( $directory . '/secrets.json', static fn (): int => strtotime( '2026-11-19T12:00:00Z' ) );
		$capture->start();
		BoosterLogger::configure_capture( $capture );
		try {
			$GLOBALS['ran_booster_test_environment_type'] = 'production';
			$GLOBALS['ran_booster_test_home_url']         = 'https://example.com';
			unset( $GLOBALS['wpdb'] );
			$dashboard = $this->dash();
			( new ReflectionProperty( Dashboard::class, 'github_visibility' ) )->setValue( $dashboard, new GitHubVisibility( new GeneralPreferenceStore(), null, new \stdClass() ) );
			self::assertFalse( $dashboard->post_save_general_settings( array_combine( array( 'scope', 'token', 'preferences' ), array( 'branch_sources', 'tok', array( 'branch_sources' => '1' ) ) ) ) );
			self::assertFalse( $dashboard->post_save_general_settings( array_combine( array( 'scope', 'token', 'preferences' ), array( 'hide_github', 'tok', array( 'hide_github' => '0' ) ) ) ) );
			foreach ( array( 'prerelease_sources', 'downgrades', 'marker-unknown-scope' ) as $invalid_scope ) {
				self::assertFalse( $dashboard->post_save_general_settings( array_combine( array( 'scope', 'token', 'preferences' ), array( $invalid_scope, 'tok', array() ) ) ) );
			}

			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Controlled option fixture.
			$GLOBALS['ran_booster_general_preference_raw'] = serialize( array_combine( array( 'branch_sources', 'branch_sources_address' ), array( true, 'example.com' ) ) );
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Controlled CAS option boundary.
			$GLOBALS['wpdb'] = new class() {
				public string $options    = 'wp_options';
				public string $last_error = '';
				public function prepare( string $query, mixed ...$arguments ): string {
					return $query . "\n" . serialize( $arguments ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Test transport.
				}
				public function get_var(): ?string {
					return $GLOBALS['ran_booster_general_preference_raw'];
				}
				/** @return list<object> */
				public function get_results(): array {
					return array();
				}
				public function query( string $query ): int {
					$parts = explode( "\n", $query, 2 );
					if ( str_starts_with( $parts[0], 'UPDATE' ) ) {
						$GLOBALS['ran_booster_general_preference_raw'] = unserialize( $parts[1] )[1]; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- Test transport.
					}
					return 1;
				}
			};
			$cas_store       = new GeneralPreferenceStore();
			$cas_dash        = $this->dash();
			( new ReflectionProperty( Dashboard::class, 'github_visibility' ) )->setValue( $cas_dash, new GitHubVisibility( $cas_store, null, $GLOBALS['wpdb'] ) );
			self::assertFalse( $cas_dash->post_save_general_settings( array_combine( array( 'scope', 'token', 'preferences' ), array( 'branch_sources', $cas_store->view_snapshot()['tokens']['branch_sources'], array( 'branch_sources' => '0' ) ) ) ) );
			self::assertFalse( PackageSourceGate::allows( 'branch_sources' ) );
			$partial_state = ( new ReflectionProperty( Dashboard::class, 'general_state' ) )->getValue( $cas_dash );
			self::assertTrue( is_array( $partial_state ) && true === ( $partial_state['feedback_warning'] ?? null ) );

			$entries = array_column( $capture->snapshot()['entries'], 'line' );
			self::assertSame(
				array_merge(
					array( '[ran-booster] General Settings save finished. {"operation":"save_branch_sources","outcome_code":"failed","state":"paused"}', '[ran-booster] General Settings save finished. {"operation":"save_hide_github","outcome_code":"failed"}' ),
					array_fill( 0, 3, '[ran-booster] General Settings save finished. {"operation":"save_settings","outcome_code":"invalid_request"}' )
				),
				array_slice( $entries, 0, 5 )
			);
			self::assertStringContainsString( '"operation":"save_branch_sources","outcome_code":"saved","state":"paused"', $entries[5] );
			self::assertStringContainsString( '"step":"clear_update_offers"', $entries[5] );
		} finally {
			BoosterLogger::configure_capture( null );
			foreach ( (array) glob( $directory . '/*' ) as $path ) {
				unlink( (string) $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Isolated fixture cleanup.
			}
			rmdir( $directory ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Isolated fixture cleanup.
		}
	}

	public function test_storage_status_cache_override_recovery_and_paused_package_counts(): void {
		$storage = $this->createMock( SecretsStorageProvisioner::class );
		$storage->expects( self::once() )->method( 'status' )->willReturn( SecretsStorageProvisioningResult::setup_available( '/private/ran-booster-store.json' ) );
		$storage->method( 'recovery_state' )->willReturn( null );
		$dashboard = $this->dash( $storage );
		self::assertSame( $dashboard->get_settings()['data']['secrets_storage'], $dashboard->get_settings()['data']['secrets_storage'] );

		$dashboard->set_secrets_storage_provisioning_result( SecretsStorageProvisioningResult::unsupported( 'test_override', 'Controlled override.' ) );
		$overridden = $dashboard->get_settings()['data'];
		self::assertSame( array( 'test_override', null ), array( $overridden['secrets_storage']['reason_code'], $overridden['secrets_storage_error'] ) );

		$dashboard->set_secrets_storage_provisioning_result( SecretsStorageProvisioningResult::manual_required( 'wp_config_unavailable', 'wp-config.php could not be updated.' ), 'storage_adopt_failed' );
		self::assertSame( array_combine( array( 'key', 'message' ), array( 'storage_adopt_failed', 'wp-config.php could not be updated.' ) ), $dashboard->get_settings()['data']['secrets_storage_error'] );

		$failing_storage = $this->createStub( SecretsStorageProvisioner::class );
		$failing_storage->method( 'status' )->willThrowException( new \RuntimeException( 'Controlled.' ) );
		self::assertSame( 'storage_status_unavailable', $this->dash( $failing_storage )->get_settings()['data']['secrets_storage']['reason_code'] );

		$GLOBALS['ran_booster_test_environment_type']  = 'production';
		$GLOBALS['ran_booster_general_preference_raw'] = \RAN\Settings\maybe_serialize( array() );
		unset( $GLOBALS['ran_booster_general_preference_cached_option'] );
		$fields  = array_fill_keys( array( 'Name', 'PluginURI', 'Version', 'Description', 'Author', 'AuthorURI', 'TextDomain', 'DomainPath', 'Title', 'AuthorName' ), '' ) + array( 'Network' => false );
		$plugins = array( Plugin::from_wp_array( 'alpha/alpha.php', $fields ), Plugin::from_wp_array( 'off/off.php', $fields ) );
		$plugins[1]->set_deployment_policy( DeploymentPolicy::DISABLED );
		try {
			self::assertSame( array( 'branch_sources' => array_combine( array( 'plugin', 'theme' ), array( 1, 0 ) ) ), $this->dash( null, $plugins )->get_settings()['data']['paused_counts'] );
			$GLOBALS['ran_booster_test_environment_type'] = 'local';
			$no_read                                      = $this->createMock( PluginRepository::class );
			$no_read->expects( self::never() )->method( 'all_booster_plugins' );
			self::assertSame( 0, $this->dash( null, $no_read )->get_settings()['data']['paused_counts']['branch_sources']['plugin'] );
		} finally {
			unset( $GLOBALS['ran_booster_general_preference_raw'], $GLOBALS['ran_booster_general_preference_cached_option'] );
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
				return array_combine( array( 'view', 'data' ), array( $view, $data ) ); }
		};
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
		try {
			$this->dispatcher( $dashboard, $enhanced )->dispatch_post_requests();
			self::fail( 'Expected wp_die: ' . $expected );
		} catch ( \RuntimeException $error ) {
			$substring ? self::assertStringContainsString( $expected, $error->getMessage() ) : self::assertSame( $expected, $error->getMessage() );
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
		$providers = new ProviderRegistry();
		$plugins   = $this->createStub( PluginRepository::class );
		$themes    = $this->createStub( ThemeRepository::class );
		$args      = array( $dashboard, $providers, new SecretsFile( null, array() ), new ManagedPackageWebhookAuthorityResolver( $plugins, $themes ), new PackageAdminController( repositories: new PackageRepositoryRequestResolver( $providers ), plugins: $plugins, themes: $themes, providers: $providers ), $this->createStub( WordPressUpdaterLock::class ) );
		return ! $enhanced ? new Dispatcher( ...$args ) : new class( ...$args ) extends Dispatcher {
			protected function redirect_to( string $url ): never {
				throw new \DomainException( 'redirect:' . $url ); }
			protected function respond_to_htmx_general_settings( bool $saved ): never {
				throw new \DomainException( $saved ? 'htmx:1' : 'htmx:0' ); }
		};
	}
}
