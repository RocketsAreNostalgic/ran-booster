<?php

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\TestCase;
use RAN\Admin\ManagedPackageWebhookAuthorityResolver;
use RAN\Admin\PackageAdminController;
use RAN\Admin\PackageRepositoryRequestResolver;
use RAN\Dashboard;
use RAN\Dispatcher;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\Secrets\SecretsFile;
use RAN\Secrets\SecretsStorageProvisioner;
use RAN\Secrets\SecretsStorageProvisioningResult;
use RAN\Settings\GeneralPreferenceStore;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\WordPress\WordPressUpdaterLock;
use ReflectionClass;
use ReflectionProperty;

require_once dirname( __DIR__ ) . '/Support/ProviderCredentialDispatcherWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Support/FeedbackWordPressFunctions.php';
require_once __DIR__ . '/AdminViewWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Support/PackageSourceGateWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Settings/GeneralPreferenceStoreWordPressFunctions.php';

final class SettingsPageTest extends TestCase {

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit lifecycle override.
	protected function setUp(): void {
		$_GET                                     = array( 'page' => 'ran-booster-settings' );
		$_POST                                    = array();
		$_SERVER['REQUEST_METHOD']                = 'POST';
		$GLOBALS['ran_booster_test_capabilities'] = array(
			'manage_options' => true,
			'update_plugins' => true,
		);
		$GLOBALS['ran_booster_test_nonce_valid']  = true;
		$GLOBALS['ran_booster_test_nonce_checks'] = array();
		$GLOBALS['ran_booster_test_capability_checks'] = array();
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit lifecycle override.
	protected function tearDown(): void {
		$_GET  = array();
		$_POST = array();
		unset( $_SERVER['REQUEST_METHOD'], $GLOBALS['ran_booster_test_capabilities'], $GLOBALS['ran_booster_test_nonce_valid'], $GLOBALS['ran_booster_test_nonce_checks'], $GLOBALS['ran_booster_test_capability_checks'] );
	}

	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_general_response_refreshes_only_the_source_notice_from_fresh_policy(): void {
		require_once dirname( __DIR__ ) . '/Support/BoosterNoticeScopeWordPressFunctions.php';
		require_once dirname( __DIR__ ) . '/Support/SourceNoticePreferenceWordPressFunctions.php';
		$GLOBALS['ran_booster_notice_scope_screen'] = null; // admin_init runs before WordPress sets the current screen.
		$GLOBALS['ran_booster_test_capabilities']   = array( 'manage_options' => true );
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Controlled fresh-option boundary.
		$GLOBALS['wpdb'] = new class() {
			public string $options    = 'wp_options';
			public string $last_error = '';
			public bool $enabled      = false;
			public int $reads         = 0;
			public bool $fail_policy  = false;
			/** @var array<string,mixed> */
			public array $document = array();
			public function prepare( string $sql, mixed ...$arguments ): string {
				unset( $arguments );
				return $sql;
			}
			public function get_var( string $sql ): string {
				unset( $sql );
				++$this->reads;
				if ( $this->fail_policy && 2 === $this->reads ) {
					$this->last_error = 'controlled';
				}
				return serialize( array( 'self_update_discovery' => $this->enabled ) + $this->document ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Controlled option fixture.
			}
		};
		$dashboard       = $this->settings_dashboard( new SettingsPageStorageProvisioner( null ) );
		( new \ReflectionProperty( Dashboard::class, 'admin_tabs' ) )->setValue( $dashboard, null );
		$off = $dashboard->render_general_settings_region( true );
		self::assertStringContainsString( 'id="ran-booster-general-region"', $off );
		$toggle = $dashboard->render_general_settings_region( true, 'self_update_discovery' );
		self::assertStringContainsString( 'id="ran-booster-general-self_update_discovery"', $toggle );
		self::assertStringNotContainsString( 'id="ran-booster-history-rows"', $toggle );
		self::assertStringNotContainsString( 'data-ran-booster-general-navigation', $toggle );
		self::assertStringNotContainsString( 'ran-booster-settings__preferences', $toggle );
		self::assertStringNotContainsString( 'ran-booster-settings__limits', $toggle );
		self::assertStringContainsString( 'hx-target="#ran-booster-general-self_update_discovery"', $toggle );
		$numeric = $dashboard->render_general_settings_region( true, 'numeric' );
		self::assertStringContainsString( 'id="ran-booster-general-numeric"', $numeric );
		self::assertStringNotContainsString( 'role="switch"', $numeric );
		self::assertStringNotContainsString( 'hx-swap-oob', $numeric );
		self::assertStringContainsString( 'data-ran-booster-unsaved>', $numeric );
		self::assertStringNotContainsString( 'data-ran-booster-unsaved role=', $numeric );
		self::assertStringNotContainsString( 'ran-booster-settings__limits', $numeric );
		self::assertStringContainsString( 'hx-target="#ran-booster-general-numeric"', $numeric );
		$hide = $dashboard->render_general_settings_region( true, 'hide_github' );
		self::assertStringContainsString( 'hx-target="#ran-booster-general-hide_github"', $hide );
		self::assertStringNotContainsString( 'ran-booster-settings__preferences', $hide );
		self::assertStringNotContainsString( 'ran-booster-settings__limits', $hide );
		self::assertStringNotContainsString( 'id="ran-booster-general-numeric"', $hide );
		self::assertSame( 1, substr_count( $off, 'id="ran-booster-core-development-notice-slot" hx-swap-oob="true"' ) );
		self::assertStringNotContainsString( 'data-ran-booster-core-development-notice', $off );
		$GLOBALS['wpdb']->enabled = true;
		$on                       = $dashboard->render_general_settings_region( true );
		self::assertSame( 1, substr_count( $on, 'data-ran-booster-core-development-notice' ) );
		self::assertSame( 1, substr_count( $on, 'id="ran-booster-core-development-notice-slot" hx-swap-oob="true"' ) );
		$GLOBALS['wpdb']->reads       = 0;
		$GLOBALS['wpdb']->fail_policy = true;
		$unknown                      = $dashboard->render_general_settings_region( true );
		self::assertStringContainsString( 'id="ran-booster-general-region"', $unknown );
		self::assertStringNotContainsString( 'hx-swap-oob', $unknown );
		self::assertStringContainsString( 'data-ran-booster-general-saved', $unknown );
		$GLOBALS['wpdb']->last_error  = '';
		$GLOBALS['wpdb']->fail_policy = false;
		$failure                      = $dashboard->render_general_settings_region( false );
		self::assertStringNotContainsString( 'data-ran-booster-general-saved', $failure );
		self::assertSame( 1, substr_count( $failure, 'data-ran-booster-core-development-notice' ) );
		$GLOBALS['ran_booster_test_capabilities'] = array(
			'manage_options'         => false,
			'manage_network_plugins' => false,
		);
		$unauthorized                             = $dashboard->render_general_settings_region( false );
		self::assertStringContainsString( 'id="ran-booster-core-development-notice-slot" hx-swap-oob="true"', $unauthorized );
		self::assertStringNotContainsString( 'data-ran-booster-core-development-notice', $unauthorized );
		$branch = $dashboard->render_general_settings_region( true, 'branch_sources' );
		self::assertStringContainsString( 'hx-target="#ran-booster-general-branch_sources"', $branch );
		self::assertStringContainsString( '<p>Branch sources are always enabled in development.</p>', $branch );
		self::assertMatchesRegularExpression( '/<input id="ran-booster-branch-sources" [^>]* checked="checked" disabled="disabled"/', $branch, 'The real projection forces it on and locked.' );
		self::assertStringNotContainsString( 'name="ran_booster[preferences][branch_sources]" value="0"', $branch );
		self::assertStringNotContainsString( 'ran-booster-general-prerelease_sources', $branch );
		self::assertStringNotContainsString( 'hx-swap-oob', $branch );
		$GLOBALS['ran_booster_test_environment_type'] = 'production';
		$GLOBALS['ran_booster_test_home_url']         = 'https://Example.COM:8443/wp/';
		$GLOBALS['wpdb']->document                    = array(
			'prerelease_sources'         => true,
			'prerelease_sources_address' => 'example.com:8443/wp',
		);
		self::assertStringContainsString( '<p>On for example.com:8443/wp</p>', $dashboard->render_general_settings_region( true, 'prerelease_sources' ), 'The line shows the address the setting is bound to, without its scheme.' );
	}

	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_general_response_source_notice_tracks_translated_settings_hook_prefix(): void {
		require_once dirname( __DIR__ ) . '/Support/BoosterNoticeScopeWordPressFunctions.php';
		require_once dirname( __DIR__ ) . '/Support/SourceNoticePreferenceWordPressFunctions.php';
		require_once dirname( __DIR__ ) . '/Support/PluginPageHooknameWordPressFunctions.php';

		$GLOBALS['ran_booster_test_plugin_page_hookname'] = static fn ( string $slug, string $parent_page ): string => 'ran-booster' === $parent_page ? 'propulseur_page_' . $slug : 'admin_page_' . $slug;
		$GLOBALS['ran_booster_notice_scope_screen']       = null;
		$GLOBALS['ran_booster_test_capabilities']         = array( 'manage_options' => true );
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Controlled fresh-option boundary.
		$GLOBALS['wpdb'] = new class() {
			public string $options    = 'wp_options';
			public string $last_error = '';
			public function prepare( string $sql, mixed ...$arguments ): string {
				unset( $arguments );
				return $sql;
			}
			public function get_var( string $sql ): string {
				unset( $sql );
				return serialize( array( 'self_update_discovery' => true ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Controlled option fixture.
			}
		};

		$dashboard = $this->settings_dashboard( new SettingsPageStorageProvisioner( null ) );
		( new ReflectionProperty( Dashboard::class, 'admin_tabs' ) )->setValue( $dashboard, null );
		$html = $dashboard->render_general_settings_region( true, 'self_update_discovery' );
		self::assertSame( 1, substr_count( $html, 'id="ran-booster-core-development-notice-slot" hx-swap-oob="true"' ) );
		self::assertSame( 1, substr_count( $html, 'data-ran-booster-core-development-notice' ) );
	}

	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_each_general_settings_save_writes_one_log_line_with_its_outcome(): void {
		$directory = sys_get_temp_dir() . '/ran-booster-settings-log-' . bin2hex( random_bytes( 8 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated capture fixture.
		self::assertTrue( mkdir( $directory, 0700 ) );
		$capture = new \RAN\Logging\TemporaryDebugCapture( $directory . '/secrets.json', static fn (): int => strtotime( '2026-11-19T12:00:00Z' ) );
		$capture->start();
		\RAN\Logging\BoosterLogger::configure_capture( $capture );
		$GLOBALS['ran_booster_test_environment_type'] = 'production';
		unset( $GLOBALS['wpdb'] ); // No database: the save fails at its transaction.
		$store     = new GeneralPreferenceStore();
		$dashboard = $this->settings_dashboard( new SettingsPageStorageProvisioner( null ) );
		( new ReflectionProperty( Dashboard::class, 'github_visibility' ) )->setValue( $dashboard, new \RAN\Admin\GitHubVisibility( $store, null, new \stdClass() ) );

		self::assertFalse(
			$dashboard->post_save_general_settings(
				array(
					'scope'       => 'prerelease_sources',
					'token'       => 'token',
					'preferences' => array( 'prerelease_sources' => '1' ),
				)
			)
		);
		self::assertFalse(
			$dashboard->post_save_general_settings(
				array(
					'scope'       => 'downgrades',
					'token'       => 'token',
					'preferences' => array( 'downgrades' => '1' ),
				)
			)
		);
		self::assertFalse(
			$dashboard->post_save_general_settings(
				array(
					'scope'       => 'hide_github',
					'token'       => 'token',
					'preferences' => array( 'hide_github' => '0' ),
				)
			)
		);
		self::assertFalse( $dashboard->post_save_general_settings( array( 'scope' => 'marker-unknown-scope' ) ) );
		$entries = array_column( $capture->snapshot()['entries'], 'line' );
		\RAN\Logging\BoosterLogger::configure_capture( null );
		foreach ( (array) glob( $directory . '/*' ) as $path ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Isolated capture fixture.
			unlink( (string) $path );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Isolated capture fixture.
		rmdir( $directory );
		self::assertSame(
			array(
				'[ran-booster] General Settings save finished. {"operation":"save_prerelease_sources","outcome_code":"failed","state":"paused"}',
				'[ran-booster] General Settings save finished. {"operation":"save_downgrades","outcome_code":"failed"}',
				'[ran-booster] General Settings save finished. {"operation":"save_hide_github","outcome_code":"failed"}',
				'[ran-booster] General Settings save finished. {"operation":"save_settings","outcome_code":"invalid_request"}',
			),
			$entries
		);
	}

	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_turning_downgrades_off_clears_no_update_offers_and_logs_no_pause(): void {
		require_once dirname( __DIR__ ) . '/Support/PackageOperationGlobalWordPressFunctions.php';
		$directory = sys_get_temp_dir() . '/ran-booster-settings-log-' . bin2hex( random_bytes( 8 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated capture fixture.
		self::assertTrue( mkdir( $directory, 0700 ) );
		$capture = new \RAN\Logging\TemporaryDebugCapture( $directory . '/secrets.json', static fn (): int => strtotime( '2026-11-19T12:00:00Z' ) );
		$capture->start();
		\RAN\Logging\BoosterLogger::configure_capture( $capture );
		$GLOBALS['ran_booster_test_environment_type'] = 'production';
		$GLOBALS['ran_booster_test_home_url']         = 'https://example.com';
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Controlled option fixture.
		$GLOBALS['ran_booster_general_preference_raw'] = serialize(
			array(
				'downgrades'                 => true,
				'downgrades_address'         => 'example.com',
				'prerelease_sources'         => true,
				'prerelease_sources_address' => 'example.com',
			)
		);
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Controlled compare-and-set option boundary.
		$GLOBALS['wpdb'] = new class() {
			public string $options    = 'wp_options';
			public string $last_error = '';
			public function prepare( string $query, mixed ...$arguments ): string {
				return $query . "\n" . serialize( $arguments ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Controlled test transport.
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
					$GLOBALS['ran_booster_general_preference_raw'] = unserialize( $parts[1] )[1]; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- Controlled test transport.
				}
				return 1;
			}
		};
		$store           = new GeneralPreferenceStore();
		$dashboard       = $this->settings_dashboard( new SettingsPageStorageProvisioner( null ) );
		( new ReflectionProperty( Dashboard::class, 'github_visibility' ) )->setValue( $dashboard, new \RAN\Admin\GitHubVisibility( $store, null, $GLOBALS['wpdb'] ) );
		$save = static fn ( string $scope ): bool => $dashboard->post_save_general_settings(
			array(
				'scope'       => $scope,
				'token'       => $store->view_snapshot()['tokens'][ $scope ],
				'preferences' => array( $scope => '0' ),
			)
		);

		self::assertTrue( $save( 'downgrades' ), 'Turning downgrades off saves without clearing cached update offers.' );
		self::assertFalse( \RAN\Deployment\PackageSourceGate::allows( 'downgrades' ) );
		self::assertTrue( \RAN\Deployment\PackageSourceGate::allows( 'prerelease_sources' ), 'Preview tracks stay allowed.' );
		// This test defines no delete_site_transient(), so an attempt to clear offers fails the save, as the Preview control shows.
		self::assertFalse( $save( 'prerelease_sources' ) );
		$entries = array_column( $capture->snapshot()['entries'], 'line' );
		\RAN\Logging\BoosterLogger::configure_capture( null );
		foreach ( (array) glob( $directory . '/*' ) as $path ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Isolated capture fixture.
			unlink( (string) $path );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Isolated capture fixture.
		rmdir( $directory );
		self::assertSame( '[ran-booster] General Settings save finished. {"operation":"save_downgrades","outcome_code":"saved"}', $entries[0], 'No paused state and no clear step.' );
		self::assertStringContainsString( '"operation":"save_prerelease_sources","outcome_code":"saved","state":"paused"', $entries[1] );
		self::assertStringContainsString( '"step":"clear_update_offers"', $entries[1] );
	}

	public function test_check_now_uses_its_own_nonce_and_never_calls_general_save(): void {
		$_POST['ran_booster'] = array( 'action' => 'check-core-updates' );
		$dashboard            = $this->createMock( Dashboard::class );
		$dashboard->expects( self::once() )->method( 'post_check_core_updates' );
		$dashboard->expects( self::never() )->method( 'post_save_general_settings' );

		$this->dispatcher( $dashboard )->dispatch_post_requests();

		self::assertSame( array( 'ran-booster-check-core-updates' ), $GLOBALS['ran_booster_test_nonce_checks'] );
		self::assertSame( array( 'manage_options', 'update_plugins' ), $GLOBALS['ran_booster_test_capability_checks'] );
	}

	public function test_general_save_requires_the_exact_three_field_route_shape_before_calling_dashboard(): void {
		$_POST['ran_booster'] = array(
			'action'      => 'save-general-settings',
			'token'       => 'token',
			'preferences' => array(),
			'extra'       => 'forbidden',
		);
		$dashboard            = $this->createMock( Dashboard::class );
		$dashboard->expects( self::never() )->method( 'post_save_general_settings' );

		try {
			$this->dispatcher( $dashboard )->dispatch_post_requests();
			self::fail( 'The additional field must be rejected before General Save.' );
		} catch ( \RuntimeException $error ) {
			self::assertStringContainsString( 'Invalid Settings request', $error->getMessage() );
		}
		self::assertSame( array( 'ran-booster-save-general-settings' ), $GLOBALS['ran_booster_test_nonce_checks'] );
	}

	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_native_save_result_is_consumable_only_when_no_storage_warning_is_present(): void {
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Supply the fresh option row read by the real Settings projection.
		$GLOBALS['wpdb'] = new class() {
			public string $options = 'wp_options';
			public string $row     = 'a:0:{}';
			public function prepare( string $query, mixed ...$arguments ): string {
				unset( $arguments );
				return $query;
			}
			public function get_var( string $query ): string {
				unset( $query );
				return $this->row;
			}
		};
		$dashboard       = $this->settings_dashboard( new SettingsPageStorageProvisioner( null ) );
		$result          = '//*[@data-ran-booster-feedback]/*[@data-feedback-key="general_saved" and @data-intent="success" and @role="status"]';
		$view            = $this->general_view( $dashboard->get_settings()['data'] );
		self::assertSame( 0.0, $view->evaluate( 'count(' . $result . ')' ) );

		$_GET['general_saved'] = '1';
		try {
			unset( $_SERVER['QUERY_STRING'], $_SERVER['REQUEST_URI'] );
			$view = $this->general_view( $dashboard->get_settings()['data'] );
			self::assertSame( 0.0, $view->evaluate( 'count(' . $result . ')' ), 'Missing raw query must fail closed.' );

			$_SERVER['REQUEST_URI'] = '/wp-admin/admin.php?page=ran-booster-settings&general.saved=1';
			$view                   = $this->general_view( $dashboard->get_settings()['data'] );
			self::assertSame( 0.0, $view->evaluate( 'count(' . $result . ')' ), 'Noncanonical REQUEST_URI must fail closed.' );

			$_SERVER['REQUEST_URI'] = '/wp-admin/admin.php#tab?general_saved=1';
			$view                   = $this->general_view( $dashboard->get_settings()['data'] );
			self::assertSame( 0.0, $view->evaluate( 'count(' . $result . ')' ), 'Fragment before query delimiter must fail closed.' );

			$_SERVER['REQUEST_URI'] = '/wp-admin/admin.php?page=ran-booster-settings&general_saved=1#tab';
			$view                   = $this->general_view( $dashboard->get_settings()['data'] );
			self::assertSame( 'Settings saved.', $view->evaluate( 'string(' . $result . ')' ) );
			unset( $_SERVER['REQUEST_URI'] );

			foreach ( array( 'page=ran-booster-settings&general.saved=1', 'page=ran-booster-settings&general+saved=1', 'page=ran-booster-settings&general%20saved=1', 'page=ran-booster-settings&general_saved=0&general.saved=1' ) as $noncanonical_query ) {
				$_SERVER['QUERY_STRING'] = $noncanonical_query;
				$view                    = $this->general_view( $dashboard->get_settings()['data'] );
				self::assertSame( 0.0, $view->evaluate( 'count(' . $result . ')' ), $noncanonical_query );
			}

			$_SERVER['QUERY_STRING'] = 'page=ran-booster-settings&general_saved=1';
			$view                    = $this->general_view( $dashboard->get_settings()['data'] );
			self::assertSame( 'Settings saved.', $view->evaluate( 'string(' . $result . ')' ) );

			$GLOBALS['wpdb']->row = 'malformed';
			$view                 = $this->general_view( $dashboard->get_settings()['data'] );
			self::assertSame( 0.0, $view->evaluate( 'count(//*[@data-feedback-key="general_saved"])' ) );
			self::assertSame( 'The saved Settings document is malformed. Runtime safety defaults remain in effect; no values were repaired.', $view->evaluate( 'string(//*[@id="ran-booster-general-error" and not(@data-feedback-key)]//p)' ) );
		} finally {
			unset( $_SERVER['QUERY_STRING'], $_SERVER['REQUEST_URI'] );
		}
	}

	public function test_settings_caches_status_and_payload_until_an_explicit_result_override(): void {
		$storage   = new SettingsPageStorageProvisioner( SecretsStorageProvisioningResult::setup_available( '/private/ran-booster-store.json' ) );
		$dashboard = $this->settings_dashboard( $storage );

		$first  = $dashboard->get_settings();
		$second = $dashboard->get_settings();

		self::assertSame( 1, $storage->status_calls );
		self::assertSame( $first['data']['secrets_storage'], $second['data']['secrets_storage'] );
		self::assertSame( 'setup_available', $first['data']['secrets_storage']['status'] );

		$dashboard->set_secrets_storage_provisioning_result( SecretsStorageProvisioningResult::unsupported( 'test_override', 'Controlled override.' ) );
		$overridden = $dashboard->get_settings();

		self::assertSame( 1, $storage->status_calls, 'An explicit result override must not invoke status again.' );
		self::assertSame( 'unsupported', $overridden['data']['secrets_storage']['status'] );
		self::assertSame( 'test_override', $overridden['data']['secrets_storage']['reason_code'] );
	}

	public function test_settings_counts_paused_packages_under_the_setting_that_pauses_them(): void {
		$GLOBALS['ran_booster_test_environment_type']  = 'production';
		$GLOBALS['ran_booster_general_preference_raw'] = \RAN\Settings\maybe_serialize( array() );
		unset( $GLOBALS['ran_booster_general_preference_cached_option'] );
		$fields  = array_fill_keys( array( 'Name', 'PluginURI', 'Version', 'Description', 'Author', 'AuthorURI', 'TextDomain', 'DomainPath', 'Title', 'AuthorName' ), '' ) + array( 'Network' => false );
		$plugins = array( \RAN\Plugin::from_wp_array( 'alpha/alpha.php', $fields ), \RAN\Plugin::from_wp_array( 'off/off.php', $fields ) );
		$plugins[1]->set_deployment_policy( \RAN\Deployment\DeploymentPolicy::DISABLED );
		$storage = new SettingsPageStorageProvisioner( SecretsStorageProvisioningResult::setup_available( '/private/ran-booster-store.json' ) );
		try {
			$counts = $this->settings_dashboard( $storage, $plugins )->get_settings()['data']['paused_counts'];
			self::assertSame(
				array(
					'branch_sources'     => array(
						'plugin' => 1,
						'theme'  => 0,
					),
					'prerelease_sources' => array(
						'plugin' => 0,
						'theme'  => 0,
					),
				),
				$counts,
				'A Disabled package is not counted.'
			);
			$GLOBALS['ran_booster_test_environment_type'] = 'local';
			self::assertSame( 0, $this->settings_dashboard( $storage, $plugins )->get_settings()['data']['paused_counts']['branch_sources']['plugin'], 'A development site pauses nothing.' );
		} finally {
			unset( $GLOBALS['ran_booster_test_environment_type'], $GLOBALS['ran_booster_general_preference_raw'], $GLOBALS['ran_booster_general_preference_cached_option'] );
		}
	}

	public function test_settings_recovers_to_an_unavailable_status_when_status_throws(): void {
		$dashboard = $this->settings_dashboard( new SettingsPageStorageProvisioner( null, new \RuntimeException( 'Controlled status failure.' ) ) );

		$result = $dashboard->get_settings();

		self::assertSame( 'unsupported', $result['data']['secrets_storage']['status'] );
		self::assertSame( 'storage_status_unavailable', $result['data']['secrets_storage']['reason_code'] );
	}

	public function test_switches_keep_native_labels_descriptions_errors_and_policy_state(): void {
		$secrets_storage    = null;
		$general_settings   = array(
			'hide_github'           => array(
				'value'  => true,
				'source' => 'saved',
				'locked' => false,
				'error'  => null,
			),
			'self_update_discovery' => array(
				'value'  => false,
				'source' => 'code',
				'locked' => true,
				'error'  => null,
			),
			'branch_sources'        => array(
				'value'  => true,
				'source' => 'saved',
				'locked' => false,
				'error'  => null,
			),
			'prerelease_sources'    => array(
				'value'  => false,
				'source' => 'saved',
				'locked' => false,
				'error'  => 'address_changed',
			),
			'max_download_bytes'    => array(
				'value'  => PHP_INT_MAX,
				'source' => 'default',
				'locked' => true,
				'error'  => null,
			),
		);
		$general_token      = 'token';
		$general_feedback   = null;
		$general_errors     = array( 'hide_github' => 'Invalid selection.' );
		$general_attempted  = array();
		$github_visibility  = array(
			'eligible' => true,
			'hidden'   => false,
			'reason'   => '',
		);
		$core_update_status = array();
		$check_available    = false;
		$native_update_url  = null;
		$development_site   = false;
		$site_address       = 'example.com/wp';
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/settings.php';
		$html     = (string) ob_get_clean();
		$view     = 'settings';
		$messages = array();
		$tabs     = array(
			array(
				'key'    => 'overview',
				'label'  => 'Overview',
				'url'    => 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=overview',
				'active' => false,
			),
			array(
				'key'    => 'portability',
				'label'  => 'Transporter',
				'url'    => 'https://example.test/wp-admin/admin.php?page=ran-booster-transporter',
				'active' => false,
			),
			array(
				'key'      => 'github',
				'label'    => 'GitHub',
				'url'      => 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=github',
				'active'   => false,
				'provider' => true,
			),
			array(
				'key'      => 'troubleshooting',
				'label'    => 'Troubleshooting',
				'url'      => 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting',
				'active'   => false,
				'provider' => false,
			),
		);
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/base.php';
		$shell_html         = (string) ob_get_clean();
		$general_navigation = $tabs;
		$general_scope      = 'hide_github';
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/settings-general.php';
		$partial_html = (string) ob_get_clean();
		unset( $general_navigation, $general_scope );
		self::assertSame( 1, preg_match( '/<nav class="ran-admin-shell__navigation ran-section-navigation ran-section-navigation--thick".*?<\/nav>/s', $shell_html, $shell_navigation ) );
		self::assertSame( 1, preg_match( '/<template data-ran-booster-general-navigation>.*?<\/template>/s', $partial_html, $partial_navigation ) );
		if ( ! isset( $shell_navigation[0], $partial_navigation[0] ) ) {
			self::fail( 'Both navigation fragments must have a complete match.' );
		}
		foreach ( array( $shell_navigation[0], $partial_navigation[0] ) as $navigation ) {
			foreach ( array( 'Overview', 'Plugins', 'Themes', 'GitHub' ) as $label ) {
				self::assertStringContainsString( '>' . $label . '</a>', $navigation );
			}
			self::assertStringNotContainsString( 'Troubleshooting', $navigation );
			self::assertStringContainsString( 'tab=github', $navigation );
		}
		preg_match_all( '/<a\b[^>]*>/', $shell_navigation[0], $shell_links );
		preg_match_all( '/<a\b[^>]*>/', $partial_navigation[0], $partial_links );
		self::assertSame( $shell_links[0], $partial_links[0], 'The in-place navigation must keep the shell link markup.' );

		self::assertSame( 1, preg_match_all( '/<h1\b/', $shell_html ) );
		self::assertStringContainsString( '>Booster</h1>', $shell_html );
		self::assertStringContainsString( '>Rockets Are Nostalgic</p>', $shell_html );
		self::assertStringContainsString( '?page=ran-booster-plugins">Plugins</a>', $shell_html );
		self::assertStringContainsString( '?page=ran-booster-themes">Themes</a>', $shell_html );
		self::assertStringNotContainsString( 'aria-current=', $shell_html );
		self::assertStringContainsString( '<h2 id="ran-booster-settings-heading"', $shell_html );
		$dom             = new \DOMDocument();
		$previous_errors = libxml_use_internal_errors( true );
		$dom->loadHTML( $html );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous_errors );
		$xpath = new \DOMXPath( $dom );
		self::assertSame( 0.0, $xpath->evaluate( 'count(//*[@data-ran-booster-autosave-description])' ) );
		self::assertStringNotContainsString( 'Changes save automatically.', $html );
		// Both preference Cards are collapsible Disclosure Cards (the Installation pattern), not static panels.
		self::assertSame( 2.0, $xpath->evaluate( 'count(//*[@id="ran-booster-general-region"]/div[@data-ran-booster-ui-disclosure="settings-card" and @data-ran-booster-ui-disclosure-density="prominent"]/details[@data-ran-booster-ui-disclosure-fallback and @open]/div[contains(@class, "ran-booster-settings__card-body") and @data-ran-booster-ui-disclosure-content])' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(//*[@id="ran-booster-general-region"]//*[@data-ran-booster-card or contains(@class, "ran-booster-panel")])' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(//*[@id="ran-booster-general-region" and @data-ran-booster-card])' ) );
		self::assertSame( 6.0, $xpath->evaluate( 'count(//form[@data-ran-booster-settings-scope]/div[@data-ran-booster-ui-notice and @data-ran-booster-admin-mutation-error]/div[@data-ran-booster-ui-notice-content][p[@data-ran-booster-ui-notice-primary] and p[@data-ran-booster-ui-notice-detail]])' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(//*[@data-ran-booster-ui-notice-mount])' ) );
		// Each scope error host is a static public Notice: core's notice classes stay, the content host is the
		// Notice description, and the decorative error icon follows it. Nothing announces through Notice.List.
		self::assertSame( 6.0, $xpath->evaluate( 'count(//form[@data-ran-booster-settings-scope]/div[@data-ran-booster-admin-mutation-error and @class="notice notice-error inline ran-wp-ui-notice ran-wp-ui-box-sizing is-error"][count(*)=2]/*[1][self::div and @class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" and @data-ran-booster-ui-notice-content]/following-sibling::*[1][local-name()="svg" and @class="ran-wp-ui-notice__icon" and @aria-hidden="true" and @focusable="false"])' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(//*[@data-wp-ui-notice-politeness or @data-wp-ui-notice-list])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//form[@data-ran-booster-settings-scope="hide_github"]/div[not(@role) and not(@data-ran-booster-general-failed)]//p[@id="ran-booster-hide-github-error" and @data-ran-booster-ui-notice-field and @data-ran-booster-ui-notice-request-field and text()="Hide GitHub UI: Invalid selection."])' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(//form[@data-ran-booster-settings-scope="hide_github"]//*[@role="alert"])' ) );

		self::assertSame( 1.0, $xpath->evaluate( 'count(//*[@id="ran-booster-general-region"]/div[@id="ran-booster-general-heading"]/details/div[@data-ran-booster-ui-disclosure-content]//*[@id="ran-booster-general-hide_github"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//*[@id="ran-booster-general-region"]/div[@id="ran-booster-general-heading"]/details/div[@data-ran-booster-ui-disclosure-content]//*[@id="ran-booster-general-self_update_discovery"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//*[@id="ran-booster-general-region"]/div[@id="ran-booster-limits-heading"]/details/div[@data-ran-booster-ui-disclosure-content]//*[@id="ran-booster-general-numeric"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//*[@id="ran-booster-general-region"]/div[@id="ran-booster-limits-heading"]/details/div[@data-ran-booster-ui-disclosure-content]//button[@id="ran-booster-save-numeric-bottom"])' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(//*[@id="ran-booster-general-region"]/div[@id="ran-booster-general-heading"]/details/div[@data-ran-booster-ui-disclosure-content]//button[@type="submit" and not(@data-ran-booster-toggle-save) and not(@form)])' ) );

		self::assertSame( 1.0, $xpath->evaluate( 'count(//fieldset[legend="Appearance"]//label[@for="ran-booster-hide-github"]//input[@type="checkbox" and @role="switch" and @checked and @aria-invalid="true" and @aria-describedby="ran-booster-hide-github-help ran-booster-hide-github-error"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//*[@id="ran-booster-hide-github-help"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//*[@id="ran-booster-hide-github-error"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//fieldset[legend="Core updates"]//label[@for="ran-booster-self-update-discovery"]//input[@role="switch" and @disabled and not(@checked) and @aria-describedby="ran-booster-self-update-discovery-help"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//*[@id="ran-booster-self-update-discovery-help"])' ) );
		// Each switch explanation is a static public Notice that stays the switch's description: informational for an
		// explanation, caution when update checks are unavailable for an unrecognised reason. Nothing announces it.
		foreach ( array(
			'ran-booster-hide-github-help'           => array( 'info', 'Saved for this site. GitHub navigation remains available.' ),
			'ran-booster-self-update-discovery-help' => array( 'warning', 'Core updates are currently unavailable.' ),
		) as $help_id => $expected ) {
			self::assertSame( 1.0, $xpath->evaluate( 'count(//fieldset/div[@id="' . $help_id . '" and @class="notice notice-' . $expected[0] . ' inline ran-booster-settings__reason ran-wp-ui-notice ran-wp-ui-box-sizing is-' . $expected[0] . '" and @data-ran-booster-ui-notice and @data-ran-booster-ui-notice-intent="' . $expected[0] . '" and not(@role) and not(@aria-live)][count(*)=2]/*[1][self::div and @class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" and @data-ran-booster-ui-notice-content and p="' . $expected[1] . '"]/following-sibling::*[1][local-name()="svg" and @aria-hidden="true"])' ), $help_id );
		}
		self::assertSame( 0.0, $xpath->evaluate( 'count(//input[@role="switch" and @aria-checked])' ) );
		self::assertSame( 5.0, $xpath->evaluate( 'count(//span[@data-ran-booster-toggle-status and @data-ran-booster-badge and @data-ran-booster-badge-intent and @role="status" and contains(@class, "ran-wp-ui-badge") and not(*)])' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(//span[@data-ran-booster-toggle-status]/span)' ) );
		foreach ( array( 'ran-booster-hide-github', 'ran-booster-self-update-discovery' ) as $switch_id ) {
			self::assertSame( 1.0, $xpath->evaluate( 'count(//label[@id="' . $switch_id . '-label" and @for="' . $switch_id . '"]/following-sibling::div[contains(@class, "ran-booster-settings__switch-row")][1]/span[@data-ran-booster-ui-switch="general-preference"]/label[@data-ran-booster-ui-switch-fallback and not(@hidden)]/input[@id="' . $switch_id . '" and @aria-labelledby="' . $switch_id . '-label"])' ) );
			self::assertSame( 1.0, $xpath->evaluate( 'count(//input[@id="' . $switch_id . '"]/parent::label/parent::span[@data-ran-booster-ui-switch="general-preference"]/following-sibling::span[@data-ran-booster-toggle-status and @role="status"])' ) );
			self::assertSame( 1.0, $xpath->evaluate( 'count(//input[@id="' . $switch_id . '"]/parent::label/following-sibling::span[@data-ran-booster-ui-switch-mount and not(node())])' ) );
			self::assertSame( 1.0, $xpath->evaluate( 'count(//input[@id="' . $switch_id . '"]/ancestor::form[1]//input[@type="checkbox" and @name])' ) );
		}
		self::assertSame( 1.0, $xpath->evaluate( 'count(//form[@data-ran-booster-settings-scope="hide_github"]//span[@data-ran-booster-toggle-status and @data-ran-booster-badge-intent="stable" and contains(@class, "is-stable-intent") and text()="On"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//form[@data-ran-booster-settings-scope="self_update_discovery"]//span[@data-ran-booster-toggle-status and @data-ran-booster-badge-intent="none" and contains(@class, "is-none-intent") and text()="Off"])' ) );
		$general_attempted = array(
			'hide_github'           => '0',
			'self_update_discovery' => '1',
		);
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/settings-general.php';
		$attempted_html  = (string) ob_get_clean();
		$attempted_dom   = new \DOMDocument();
		$previous_errors = libxml_use_internal_errors( true );
		$attempted_dom->loadHTML( $attempted_html );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous_errors );
		$attempted_xpath = new \DOMXPath( $attempted_dom );
		self::assertSame( 1.0, $attempted_xpath->evaluate( 'count(//form[@data-ran-booster-settings-scope="hide_github"]//input[@id="ran-booster-hide-github" and not(@checked)])' ) );
		self::assertSame( 1.0, $attempted_xpath->evaluate( 'count(//form[@data-ran-booster-settings-scope="hide_github"]//span[@data-ran-booster-toggle-status and @data-ran-booster-badge and text()="On"])' ) );
		self::assertSame( 1.0, $attempted_xpath->evaluate( 'count(//form[@data-ran-booster-settings-scope="self_update_discovery"]//input[@id="ran-booster-self-update-discovery" and @checked])' ) );
		self::assertSame( 1.0, $attempted_xpath->evaluate( 'count(//form[@data-ran-booster-settings-scope="self_update_discovery"]//span[@data-ran-booster-toggle-status and @data-ran-booster-badge and text()="Off"])' ) );
		$github_visibility['eligible'] = false;
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/settings-general.php';
		$ineligible_html = (string) ob_get_clean();
		$previous_errors = libxml_use_internal_errors( true );
		$attempted_dom->loadHTML( $ineligible_html );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous_errors );
		$attempted_xpath = new \DOMXPath( $attempted_dom );
		self::assertSame( 1.0, $attempted_xpath->evaluate( 'count(//form[@data-ran-booster-settings-scope="hide_github" and @data-ran-booster-confirmed="0"]//span[@data-ran-booster-toggle-status and @data-ran-booster-badge-intent="none" and contains(@class, "is-none-intent") and text()="Off"])' ) );
		$github_visibility['eligible'] = true;
		$general_attempted             = array();

		self::assertSame( 0.0, $xpath->evaluate( 'count(//*[@data-ran-booster-core-toggle])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//form[@data-ran-booster-settings-scope="hide_github"]//input[@type="checkbox" and @name="ran_booster[preferences][hide_github]" and @id="ran-booster-hide-github"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//form[@data-ran-booster-settings-scope="self_update_discovery"]//input[@type="checkbox" and @name="ran_booster[preferences][self_update_discovery]" and @id="ran-booster-self-update-discovery"])' ) );
		foreach ( array(
			'Appearance'      => array( 'RAN_BOOSTER_HIDE_GITHUB_UI' ),
			'Core updates'    => array( 'RAN_BOOSTER_SELF_UPDATE_MODE' ),
			'History'         => array( 'RAN_BOOSTER_HISTORY_ROWS', 'RAN_BOOSTER_HISTORY_DAYS' ),
			'Download limits' => array( 'RAN_BOOSTER_MAX_DOWNLOAD_BYTES' ),
			'Downgrades'      => array( 'RAN_BOOSTER_ALLOW_DOWNGRADES' ),
		) as $legend => $constants ) {
			self::assertSame( 1.0, $xpath->evaluate( 'count(//fieldset[legend="' . $legend . '"]/div[@class="ran-booster-settings__configuration" and @data-ran-booster-ui-disclosure="settings-configuration" and @data-ran-booster-ui-disclosure-density="compact"]/details[@data-ran-booster-ui-disclosure-fallback and not(@open) and summary="Configuration constants" and div[@data-ran-booster-ui-disclosure-content]])' ) );
			foreach ( $constants as $constant ) {
				self::assertSame( 1.0, $xpath->evaluate( 'count(//fieldset[legend="' . $legend . '"]/div[@class="ran-booster-settings__configuration" and @data-ran-booster-ui-disclosure="settings-configuration" and @data-ran-booster-ui-disclosure-density="compact"]/details//code[text()="' . $constant . '"])' ) );
			}
		}
		self::assertSame( 7.0, $xpath->evaluate( 'count(//div[@class="ran-booster-settings__configuration" and @data-ran-booster-ui-disclosure="settings-configuration" and @data-ran-booster-ui-disclosure-density="compact"]/details[@data-ran-booster-ui-disclosure-fallback and not(@open) and summary="Configuration constants" and div[@data-ran-booster-ui-disclosure-content]])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//fieldset[legend="Core updates"]//button[@form="ran-booster-check-core-updates" and @disabled and @aria-describedby="ran-booster-self-update-discovery-help"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//form[@id="ran-booster-check-core-updates"]//input[@name="ran_booster[action]" and @value="check-core-updates"])' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(//*[@id="ran-booster-check-updates-unavailable"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//div[contains(@class, "ran-booster-settings__update-summary")][./dl[contains(@class, "ran-booster-settings__update-facts")]/div/dt[text()="Latest check result"] and ./dl/following-sibling::button[1][text()="Check for updates"]])' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(//div[contains(@class, "ran-booster-settings__update-controls")]/button)' ) );
		self::assertStringNotContainsString( 'ran-booster-check-updates-help', $html );
		self::assertSame( 1, substr_count( $html, 'No completed check recorded' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//input[@type="hidden" and @name="ran_booster[preferences][hide_github]" and @value="0"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//form[@data-ran-booster-settings-scope="numeric"]//button[@type="submit" and @disabled])' ), 'All numeric controls are configuration-locked, so their empty form cannot be submitted.' );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//form[@data-ran-booster-settings-scope="numeric"]//button[@id="ran-booster-save-numeric-bottom" and @type="submit"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//form[@data-ran-booster-settings-scope="numeric"]//*[@data-ran-booster-unsaved and not(@role) and not(@aria-live) and not(@aria-hidden) and contains(concat(" ", normalize-space(@class), " "), " screen-reader-text ")])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//form[@data-ran-booster-settings-scope="numeric"]//fieldset[legend="Download limits"]/following-sibling::div//button[@id="ran-booster-save-numeric-bottom"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//form[@data-ran-booster-settings-scope="hide_github"]//button[@type="submit" and not(@disabled)])' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(//input[@type="hidden" and @name="ran_booster[preferences][self_update_discovery]"])' ) );
		$general_errors                           = array();
		$general_settings['hide_github']['error'] = 'invalid_code';
		$general_scope                            = 'hide_github';
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/settings-general.php';
		$config_html     = (string) ob_get_clean();
		$config_dom      = new \DOMDocument();
		$previous_errors = libxml_use_internal_errors( true );
		$config_dom->loadHTML( $config_html );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous_errors );
		$config_xpath = new \DOMXPath( $config_dom );
		self::assertSame( 1.0, $config_xpath->evaluate( 'count(//div[@data-ran-booster-ui-notice and not(@role) and not(@hidden) and not(@data-ran-booster-general-failed)]/div[@data-ran-booster-ui-notice-content]/p[@id="ran-booster-hide-github-error" and @data-ran-booster-ui-notice-field and not(@data-ran-booster-ui-notice-request-field)])' ) );
		self::assertSame( 1.0, $config_xpath->evaluate( 'count(//div[@data-ran-booster-ui-notice]/div/p[@data-ran-booster-ui-notice-primary and not(text())])' ) );
		self::assertSame( 1.0, $config_xpath->evaluate( 'count(//div[@data-ran-booster-ui-notice]/div/p[@data-ran-booster-ui-notice-detail and @hidden])' ) );
		unset( $general_scope );
		$general_settings['hide_github']['error'] = null;
		$general_errors                           = array( 'hide_github' => 'Invalid selection.' );
		$general_feedback                         = 'Settings changed. Review the values.';
		$general_save_succeeded                   = false;
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/settings-general.php';
		$failed = (string) ob_get_clean();
		self::assertStringContainsString( 'id="ran-booster-general-error" class="notice notice-info inline ran-wp-ui-notice ran-wp-ui-box-sizing is-error" data-ran-booster-admin-mutation-error data-ran-booster-ui-notice role="alert" tabindex="-1"><div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content>', $failed );
		self::assertStringContainsString( 'Settings changed. Review the values.', $failed );
		$failed_dom      = new \DOMDocument();
		$previous_errors = libxml_use_internal_errors( true );
		$failed_dom->loadHTML( $failed );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous_errors );
		$failed_xpath = new \DOMXPath( $failed_dom );
		self::assertSame( 1.0, $failed_xpath->evaluate( 'count(//*[@role="alert"])' ) );
		self::assertSame( 1.0, $failed_xpath->evaluate( 'count(//*[@id="ran-booster-general-error" and @role="alert"])' ) );
		self::assertSame( 1.0, $failed_xpath->evaluate( 'count(//*[@id="ran-booster-hide-github-error" and @data-ran-booster-ui-notice-field])' ) );
		$general_scope = 'hide_github';
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/settings-general.php';
		$scoped_failure  = (string) ob_get_clean();
		$previous_errors = libxml_use_internal_errors( true );
		$failed_dom->loadHTML( $scoped_failure );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous_errors );
		$failed_xpath = new \DOMXPath( $failed_dom );
		self::assertSame( 1.0, $failed_xpath->evaluate( 'count(//*[@role="alert"])' ) );
		self::assertSame( 1.0, $failed_xpath->evaluate( 'count(//*[@data-ran-booster-general-failed and @role="alert"]/div[p[@data-ran-booster-ui-notice-primary and text()="Settings changed. Review the values."] and p[@data-ran-booster-ui-notice-detail and not(@hidden)]])' ) );
		unset( $general_scope );
		unset( $general_save_succeeded );
		$general_feedback = 'Settings saved.';
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/settings-general.php';
		$fallback = (string) ob_get_clean();
		self::assertStringContainsString( 'Settings saved.', $fallback );
		self::assertStringNotContainsString( 'data-ran-booster-admin-mutation-error role="alert" tabindex="-1"', $fallback );
	}

	public function test_package_source_switches_save_on_their_own_scopes_and_explain_their_state(): void {
		$switch   = static fn ( bool $value, string $source = 'saved', ?string $error = null ): array => array(
			'value'  => $value,
			'source' => $source,
			'locked' => 'code' === $source,
			'error'  => $error,
		);
		$bindings = array(
			'general_settings'   => array(
				'hide_github'           => $switch( false, 'default' ),
				'self_update_discovery' => $switch( false, 'default' ),
				'branch_sources'        => $switch( true ),
				'prerelease_sources'    => $switch( false, 'saved', 'address_changed' ),
				'downgrades'            => $switch( true ),
			),
			'general_tokens'     => array(
				'branch_sources'     => 'branch-token',
				'prerelease_sources' => 'preview-token',
				'downgrades'         => 'downgrades-token',
			),
			'development_site'   => false,
			'site_address'       => 'example.com:8443/wp',
			'paused_counts'      => array(
				'branch_sources'     => array(
					'plugin' => 1,
					'theme'  => 0,
				),
				'prerelease_sources' => array(
					'plugin' => 0,
					'theme'  => 2,
				),
			),
			'general_scope'      => 'all',
			'general_token'      => 'token',
			'general_feedback'   => null,
			'general_errors'     => array(),
			'general_attempted'  => array(),
			'github_visibility'  => array(
				'eligible' => true,
				'hidden'   => false,
				'reason'   => '',
			),
			'core_update_status' => array(),
			'check_available'    => false,
			'native_update_url'  => null,
		);
		$form     = static fn ( string $scope ): string => '//div[@id="ran-booster-general-' . $scope . '"]/form[@data-ran-booster-settings-scope="' . $scope . '" and @hx-target="#ran-booster-general-' . $scope . '"]';
		$help     = static fn ( \DOMXPath $xpath, string $id ): string => trim( (string) $xpath->evaluate( 'string(//div[@id="' . $id . '-help"]//p)' ) );

		$xpath = $this->general_view( $bindings );
		foreach ( array(
			'branch_sources'     => array( 'ran-booster-branch-sources', 'Allow branch sources', 'branch-token', 'Branch sources' ),
			'prerelease_sources' => array( 'ran-booster-prerelease-sources', 'Allow Preview tracks', 'preview-token', 'Preview tracks' ),
			'downgrades'         => array( 'ran-booster-downgrades', 'Allow downgrades', 'downgrades-token', 'Downgrades' ),
		) as $scope => [ $id, $label, $token, $legend ] ) {
			self::assertSame( 1.0, $xpath->evaluate( 'count(//div[@id="ran-booster-general-heading"]' . $form( $scope ) . '/fieldset[@class="ran-booster-settings__group" and legend="' . $legend . '"])' ), $scope . ': its own group inside its own form, as Appearance.' );
			self::assertSame( 1.0, $xpath->evaluate( 'count(' . $form( $scope ) . '[input[@name="ran_booster[action]" and @value="save-general-settings"] and input[@name="ran_booster[scope]" and @value="' . $scope . '"] and input[@name="ran_booster[token]" and @value="' . $token . '"] and fieldset/input[@type="hidden" and @name="ran_booster[preferences][' . $scope . ']" and @value="0"]])' ), $scope );
			self::assertSame( 1.0, $xpath->evaluate( 'count(' . $form( $scope ) . '/fieldset/label[@id="' . $id . '-label" and @for="' . $id . '" and .="' . $label . '"]/following-sibling::div[1]/span[@data-ran-booster-ui-switch="general-preference"]/label[@data-ran-booster-ui-switch-fallback]/input[@id="' . $id . '" and @type="checkbox" and @role="switch" and @name="ran_booster[preferences][' . $scope . ']" and @value="1" and not(@disabled) and not(@aria-invalid) and @aria-describedby="' . $id . '-help"])' ), $scope );
			self::assertSame( 1.0, $xpath->evaluate( 'count(' . $form( $scope ) . '//button[@id="ran-booster-save-' . $scope . '" and @type="submit" and @data-ran-booster-toggle-save and not(@disabled)])' ), $scope );
			self::assertSame( 1.0, $xpath->evaluate( 'count(' . $form( $scope ) . '/div[@data-ran-booster-admin-mutation-error and @hidden])' ), $scope . ' shows no error.' );
			self::assertSame( 1.0, $xpath->evaluate( 'count(' . $form( $scope ) . '//details//code[text()="RAN_BOOSTER_ALLOW_' . strtoupper( $scope ) . '"])' ), $scope );
		}
		self::assertSame( 1.0, $xpath->evaluate( 'count(//input[@id="ran-booster-branch-sources" and @checked])' ) );
		self::assertSame( 'On for example.com:8443/wp', $help( $xpath, 'ran-booster-branch-sources' ) );
		self::assertSame( 'On', trim( (string) $xpath->evaluate( 'string(' . $form( 'branch_sources' ) . '//span[@data-ran-booster-toggle-status])' ) ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//input[@id="ran-booster-prerelease-sources" and not(@checked)])' ) );
		self::assertSame( 'Turned off: the site address changed.', $help( $xpath, 'ran-booster-prerelease-sources' ), 'A copied database explains itself instead of raising an error.' );
		self::assertSame( 'Off', trim( (string) $xpath->evaluate( 'string(' . $form( 'prerelease_sources' ) . '//span[@data-ran-booster-toggle-status])' ) ) );
		self::assertSame( 'Allow preview release tracks.', trim( (string) $xpath->evaluate( 'string(' . $form( 'prerelease_sources' ) . '/fieldset/p[@class="description"])' ) ) );
		self::assertSame( 'Allow installation of older releases.', trim( (string) $xpath->evaluate( 'string(' . $form( 'downgrades' ) . '/fieldset/p[@class="description"])' ) ), 'Downgrades pause nothing, so the row has no paused count.' );
		self::assertSame( 'On for example.com:8443/wp', $help( $xpath, 'ran-booster-downgrades' ) );
		$paused = '/fieldset/p[@class="description" and starts-with(., "Paused:")]';
		self::assertSame( 2.0, $xpath->evaluate( 'count(//p[@class="description" and starts-with(., "Paused:")])' ), 'One count per switch.' );
		self::assertSame( 'Paused: 1 plugin', (string) $xpath->evaluate( 'string(' . $form( 'branch_sources' ) . $paused . ')' ), 'A zero part is dropped.' );
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $form( 'branch_sources' ) . $paused . '/a[contains(@href, "page=ran-booster-plugins&attention=paused") and .="1 plugin"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $form( 'prerelease_sources' ) . $paused . '/a[contains(@href, "page=ran-booster-themes&attention=paused") and .="2 themes"])' ) );
		$bindings['paused_counts']['branch_sources']['plugin'] = 0;
		$xpath = $this->general_view( $bindings );
		self::assertSame( 0.0, $xpath->evaluate( 'count(' . $form( 'branch_sources' ) . $paused . ')' ), 'Nothing paused by a switch shows no line.' );
		self::assertSame( 'Paused: 2 themes', (string) $xpath->evaluate( 'string(' . $form( 'prerelease_sources' ) . $paused . ')' ) );
		$bindings['paused_counts']['branch_sources']['plugin'] = 1;

		// The store reports both forced on and locked on a development site.
		$bindings['development_site']                       = true;
		$bindings['general_settings']['branch_sources']     = array(
			'value'  => true,
			'source' => 'default',
			'locked' => true,
			'error'  => null,
		);
		$bindings['general_settings']['prerelease_sources'] = $bindings['general_settings']['branch_sources'];
		$bindings['general_settings']['downgrades']         = $bindings['general_settings']['branch_sources'];
		$xpath = $this->general_view( $bindings );
		foreach ( array(
			'branch_sources'     => array( 'ran-booster-branch-sources', 'Branch sources are always enabled in development.' ),
			'prerelease_sources' => array( 'ran-booster-prerelease-sources', 'Preview tracks are always enabled in development.' ),
			'downgrades'         => array( 'ran-booster-downgrades', 'Downgrades are always enabled in development.' ),
		) as $scope => [ $id, $line ] ) {
			self::assertSame( $line, $help( $xpath, $id ) );
			self::assertSame( 1.0, $xpath->evaluate( 'count(//input[@id="' . $id . '" and @checked and @disabled])' ), $scope . ' is forced on and cannot be changed.' );
			self::assertSame( 'On', trim( (string) $xpath->evaluate( 'string(' . $form( $scope ) . '//span[@data-ran-booster-toggle-status])' ) ) );
			self::assertSame( 0.0, $xpath->evaluate( 'count(//input[@type="hidden" and @name="ran_booster[preferences][' . $scope . ']"])' ) );
			self::assertSame( 1.0, $xpath->evaluate( 'count(//button[@id="ran-booster-save-' . $scope . '" and @disabled])' ) );
		}

		$bindings['development_site']                       = false;
		$bindings['general_settings']['branch_sources']     = $switch( true, 'code' );
		$bindings['general_settings']['prerelease_sources'] = $switch( false, 'code', 'invalid_code' );
		$xpath = $this->general_view( $bindings );
		foreach ( array(
			'branch_sources'     => 'ran-booster-branch-sources',
			'prerelease_sources' => 'ran-booster-prerelease-sources',
		) as $scope => $id ) {
			self::assertSame( 'Set in configuration.', $help( $xpath, $id ) );
			self::assertSame( 1.0, $xpath->evaluate( 'count(//input[@id="' . $id . '" and @disabled])' ) );
			self::assertSame( 0.0, $xpath->evaluate( 'count(//input[@type="hidden" and @name="ran_booster[preferences][' . $scope . ']"])' ) );
			self::assertSame( 1.0, $xpath->evaluate( 'count(//button[@id="ran-booster-save-' . $scope . '" and @disabled])' ) );
		}
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $form( 'prerelease_sources' ) . '/div[@data-ran-booster-admin-mutation-error and not(@hidden)]//p[@id="ran-booster-prerelease-sources-error" and .="Allow Preview tracks: The configured value is invalid. Correct the named constant; runtime safety restrictions still apply."])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//input[@id="ran-booster-prerelease-sources" and @aria-invalid="true" and @aria-describedby="ran-booster-prerelease-sources-help ran-booster-prerelease-sources-error"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $form( 'branch_sources' ) . '/div[@data-ran-booster-admin-mutation-error and @hidden])' ) );

		$bindings['general_settings']['branch_sources'] = $switch( false );
		$bindings['general_scope']                      = 'prerelease_sources';
		$xpath = $this->general_view( $bindings );
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $form( 'prerelease_sources' ) . ')' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(//fieldset[legend="Branch sources"] | //*[@id="ran-booster-general-branch_sources"] | //*[@id="ran-booster-general-region"] | //*[@id="ran-booster-general-hide_github"])' ), 'A scoped response renders only its own switch.' );

		$bindings['general_scope'] = 'branch_sources';
		$xpath                     = $this->general_view( $bindings );
		self::assertSame( 0.0, $xpath->evaluate( 'count(//div[@id="ran-booster-branch-sources-help"])' ), 'A switch that is simply off needs no line.' );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//input[@id="ran-booster-branch-sources" and not(@checked) and not(@aria-describedby)])' ) );
	}

	/** @param array<string,mixed> $bindings */
	private function general_view( array $bindings ): \DOMXPath {
		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Binds the caller-supplied view variables as Dashboard does.
		extract( $bindings );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/settings-general.php';
		$dom             = new \DOMDocument();
		$previous_errors = libxml_use_internal_errors( true );
		$dom->loadHTML( '<?xml encoding="UTF-8">' . (string) ob_get_clean() );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous_errors );
		return new \DOMXPath( $dom );
	}

	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	public function test_preference_cards_are_open_collapsible_cards_with_group_name_summaries_and_a_history_footer(): void {
		$secrets_storage    = null;
		$general_settings   = array(
			'hide_github'           => array(
				'value'  => false,
				'source' => 'default',
				'locked' => false,
				'error'  => null,
			),
			'self_update_discovery' => array(
				'value'  => true,
				'source' => 'saved',
				'locked' => false,
				'error'  => null,
			),
			'branch_sources'        => array(
				'value'  => false,
				'source' => 'default',
				'locked' => false,
				'error'  => null,
			),
			'prerelease_sources'    => array(
				'value'  => false,
				'source' => 'default',
				'locked' => false,
				'error'  => null,
			),
			'downgrades'            => array(
				'value'  => false,
				'source' => 'default',
				'locked' => false,
				'error'  => null,
			),
			'history_rows'          => array(
				'value'  => 2000,
				'source' => 'default',
				'locked' => false,
				'error'  => null,
			),
			'history_days'          => array(
				'value'  => 30,
				'source' => 'default',
				'locked' => false,
				'error'  => null,
			),
			'max_download_bytes'    => array(
				'value'  => 52428800,
				'source' => 'default',
				'locked' => false,
				'error'  => null,
			),
		);
		$general_token      = 'token';
		$general_feedback   = null;
		$general_errors     = array();
		$general_attempted  = array();
		$github_visibility  = array(
			'eligible' => true,
			'hidden'   => false,
			'reason'   => '',
		);
		$core_update_status = array();
		$check_available    = false;
		$native_update_url  = null;
		$development_site   = false;
		$site_address       = 'example.com/wp';
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/settings.php';
		$html            = (string) ob_get_clean();
		$dom             = new \DOMDocument();
		$previous_errors = libxml_use_internal_errors( true );
		$dom->loadHTML( '<?xml encoding="UTF-8">' . $html );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous_errors );
		$xpath = new \DOMXPath( $dom );

		// Heading semantics: the page outline stays h2 Settings, then one h3 title per Card.
		self::assertSame( 1.0, $xpath->evaluate( 'count(//h2)' ) );
		self::assertSame( 3.0, $xpath->evaluate( 'count(//div[@data-ran-booster-ui-disclosure="settings-card" or contains(@class, "ran-booster-settings__card")]//*[self::h3 or @data-ran-booster-ui-disclosure-heading="h3"])' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(//h4)' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//h3[@class="ran-booster-troubleshooting__entry-title" and .="Secure credential storage"])' ), 'The unavailable storage Card keeps a real h3 title and no disclosure.' );
		self::assertSame( 1, substr_count( $html, 'Storage status is unavailable. No setup or recovery action has been performed.' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(//div[@id="ran-booster-storage"]//details)' ) );

		// General preferences: open by default, summary from the group legends, no badge in the header.
		$general = '//div[@id="ran-booster-general-heading"]';
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $general . '/details[@open]/summary[@aria-label="General preferences"]/span[@data-ran-booster-ui-disclosure-heading="h3"]/span[@class="ran-booster-troubleshooting__entry-title" and .="General preferences"])' ) );
		self::assertSame( 'Appearance · Core updates · Branch sources · Preview tracks · Downgrades', trim( (string) $xpath->evaluate( 'string(' . $general . '/details/summary//span[@class="ran-booster-troubleshooting__entry-description"])' ) ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(' . $general . '/details/summary//*[@data-ran-booster-ui-disclosure-meta or @data-ran-booster-badge])' ) );
		$legends = array();
		$count   = (int) $xpath->evaluate( 'count(' . $general . '//fieldset/legend)' );
		for ( $index = 1; $index <= $count; ++$index ) {
			$legends[] = trim( (string) $xpath->evaluate( 'string((' . $general . '//fieldset/legend)[' . $index . '])' ) );
		}
		self::assertSame( 'Appearance · Core updates · Branch sources · Preview tracks · Downgrades', implode( ' · ', $legends ), 'The summary is built from the group legends.' );
		// Switch badges stay in the body next to their switches.
		self::assertSame( 5.0, $xpath->evaluate( 'count(' . $general . '/details/div[@data-ran-booster-ui-disclosure-content]//span[@data-ran-booster-toggle-status])' ) );

		// History and download limits: open by default, summary from group legends, no badge.
		$limits = '//div[@id="ran-booster-limits-heading"]';
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $limits . '/details[@open]/summary[@aria-label="History and download limits"]/span[@data-ran-booster-ui-disclosure-heading="h3"])' ) );
		self::assertSame( 'History · Download limits', trim( (string) $xpath->evaluate( 'string(' . $limits . '/details/summary//span[@class="ran-booster-troubleshooting__entry-description"])' ) ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(' . $limits . '/details/summary//*[@data-ran-booster-ui-disclosure-meta or @data-ran-booster-badge])' ) );
		$legends = array();
		$count   = (int) $xpath->evaluate( 'count(' . $limits . '//fieldset/legend)' );
		for ( $index = 1; $index <= $count; ++$index ) {
			$legends[] = trim( (string) $xpath->evaluate( 'string((' . $limits . '//fieldset/legend)[' . $index . '])' ) );
		}
		self::assertSame( 'History · Download limits', implode( ' · ', $legends ) );

		// The Save changes footer: a band inside the form and the Card body (so a collapsed Card hides it), after the
		// last group, with the button and its screen-reader status unchanged.
		$form = $limits . '/details/div[@data-ran-booster-ui-disclosure-content]//form[@data-ran-booster-settings-scope="numeric"]';
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $form . '/div[contains(concat(" ", normalize-space(@class), " "), " ran-booster-settings__card-footer ") and contains(concat(" ", normalize-space(@class), " "), " ran-booster-settings__save-actions ") and @data-ran-booster-card-footer])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $form . '/fieldset[legend="Download limits"]/following-sibling::*[1][@data-ran-booster-card-footer])' ), 'The footer follows the last group.' );
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $form . '/*[last()][@data-ran-booster-card-footer])' ), 'The footer is the last element of the form.' );
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $form . '/div[@data-ran-booster-card-footer]/button[@id="ran-booster-save-numeric-bottom" and @type="submit" and not(@form) and not(@disabled)])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $form . '/div[@data-ran-booster-card-footer]/button[1]/following-sibling::span[@data-ran-booster-unsaved and contains(concat(" ", normalize-space(@class), " "), " screen-reader-text ") and .="No pending numeric changes."])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $limits . '/details/div[contains(@class, "ran-booster-settings__card-body--footed")])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//*[@data-ran-booster-card-footer])' ), 'Only the History Card has a footer.' );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//button[@id="ran-booster-save-numeric-bottom"])' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(' . $general . '//*[@data-ran-booster-card-footer])' ) );

		// The derived branch ceiling is background, so it sits once in the shared Popover beside the download hint (#783).
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $form . '/fieldset[legend="Download limits"]/div[contains(@class, "ran-booster-popover-anchor")][p[@class="description" and .="Limits the compressed repository ZIP."]]/details[@data-ran-booster-popover and not(@open) and summary/span[@class="screen-reader-text" and .="About branch package limits"]]/div[@data-ran-booster-popover-content]/p[starts-with(., "Branch packages have a separate expanded-content ceiling of 200 MiB")])' ) );
		self::assertSame( 1, substr_count( $html, 'expanded-content ceiling' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(//details[@data-ran-booster-popover]/descendant-or-self::*[@id])' ), 'A popover holds no id, so no aria-describedby can point at text that leaves the page.' );

		// Without JavaScript the native details keep every control reachable, open.
		self::assertSame( 2.0, $xpath->evaluate( 'count(//div[@data-ran-booster-ui-disclosure="settings-card"]/details[@open])' ) );
	}

	public function test_settings_card_is_one_shared_mechanism_with_the_installation_cards(): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local view contract inspection.
		$card = (string) file_get_contents( dirname( __DIR__, 2 ) . '/views/settings-card.php' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local view contract inspection.
		$entry = (string) file_get_contents( dirname( __DIR__, 2 ) . '/views/troubleshooting-installation-entry.php' );
		foreach ( array( 'data-ran-booster-ui-disclosure-density="prominent"', 'data-ran-booster-ui-disclosure-fallback', 'data-ran-booster-ui-disclosure-heading', 'data-ran-booster-ui-disclosure-meta', 'data-ran-booster-ui-disclosure-content', 'ran-booster-troubleshooting__entry-heading', 'ran-booster-troubleshooting__entry-description' ) as $hook ) {
			self::assertStringContainsString( $hook, $card, $hook );
			self::assertStringContainsString( $hook, $entry, $hook );
		}
		self::assertStringContainsString( 'data-ran-booster-ui-disclosure="settings-card"', $card );
		self::assertStringContainsString( 'data-ran-booster-ui-disclosure-heading="h3"', $card );
	}

	public function test_enhanced_general_save_reports_only_full_success(): void {
		$_SERVER['HTTP_HX_REQUEST'] = 'true';
		$_POST['ran_booster']       = array(
			'action'      => 'save-general-settings',
			'token'       => 'token',
			'preferences' => array(),
		);
		foreach ( array( true, false ) as $saved ) {
			$dashboard = $this->createMock( Dashboard::class );
			$dashboard->expects( self::once() )->method( 'post_save_general_settings' )->willReturn( $saved );
			try {
				$this->dispatcher( $dashboard, true )->dispatch_post_requests();
				self::fail( 'Enhanced response must terminate the request.' );
			} catch ( SettingsEnhancedResponse $response ) {
				self::assertSame( $saved, $response->saved );
			}
		}
		unset( $_SERVER['HTTP_HX_REQUEST'] );
		self::assertSame( array( 'ran-booster-save-general-settings', 'ran-booster-save-general-settings' ), $GLOBALS['ran_booster_test_nonce_checks'] );
	}

	/** @param list<\RAN\Plugin> $plugins */
	private function settings_dashboard( SecretsStorageProvisioner $storage, array $plugins = array() ): SettingsPageDashboard {
		$dashboard = ( new ReflectionClass( SettingsPageDashboard::class ) )->newInstanceWithoutConstructor();
		foreach ( array(
			'general_preferences' => new GeneralPreferenceStore(),
			'secrets_storage'     => $storage,
			'plugins'             => new class( $plugins ) extends PluginRepository {
				/** @param list<\RAN\Plugin> $packages */
				public function __construct( private array $packages ) {}
				public function all_booster_plugins(): array {
					return $this->packages;
				}
			},
			'themes'              => new class() extends ThemeRepository {
				public function __construct() {}
				public function all_booster_themes(): array {
					return array();
				}
			},
		) as $property => $value ) {
			( new ReflectionProperty( Dashboard::class, $property ) )->setValue( $dashboard, $value );
		}

		return $dashboard;
	}

	private function dispatcher( Dashboard $dashboard, bool $enhanced = false ): Dispatcher {
		$providers = new ProviderRegistry();
		$plugins   = new class() extends PluginRepository { public function __construct() {} };
		$themes    = new class() extends ThemeRepository { public function __construct() {} };
		$class     = $enhanced ? SettingsEnhancedDispatcher::class : Dispatcher::class;
		return new $class(
			$dashboard,
			$providers,
			new SecretsFile( null, array() ),
			new ManagedPackageWebhookAuthorityResolver( $plugins, $themes ),
			new PackageAdminController( repositories: new PackageRepositoryRequestResolver( $providers ), plugins: $plugins, themes: $themes, providers: $providers ),
			$this->createStub( WordPressUpdaterLock::class )
		);
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- The renderer spy and status double keep the fixed Settings cache contract local to this route test.
final class SettingsPageDashboard extends Dashboard {

	/** @return array{view:string,data:array<string,mixed>} */
	protected function render( $view, $data = array() ): array {
		return array(
			'view' => $view,
			'data' => $data,
		);
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- The status double needs only the controlled provisioning boundary used by the cache test.
final class SettingsPageStorageProvisioner extends SecretsStorageProvisioner {

	public int $status_calls = 0;

	public function __construct( private readonly ?SecretsStorageProvisioningResult $result, private readonly ?\Throwable $failure = null ) {
	}

	public function status(): SecretsStorageProvisioningResult {
		++$this->status_calls;
		if ( null !== $this->failure ) {
			throw $this->failure;
		}

		return $this->result ?? throw new \LogicException( 'A controlled Settings status result is required.' );
	}

	/** @return array<string,mixed>|null */
	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- Preserve the provisioning contract while this status double deliberately suppresses recovery work.
	public function recovery_state( SecretsStorageProvisioningResult $status ): ?array {
		return null;
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Local dispatcher response spy.
final class SettingsEnhancedDispatcher extends Dispatcher {
	protected function respond_to_htmx_general_settings( bool $saved ): never {
		throw new SettingsEnhancedResponse( $saved );
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Local response sentinel.
final class SettingsEnhancedResponse extends \RuntimeException {
	public function __construct( public readonly bool $saved ) {
		parent::__construct();
	}
}
