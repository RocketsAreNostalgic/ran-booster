<?php

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\Admin\ManagedPackageWebhookAuthorityResolver;
use RAN\Admin\PackageAdminController;
use RAN\PackageRepositoryRequestResolver;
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
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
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
		$GLOBALS['ran_booster_test_home_url']         = 'https://www.Example.COM:8443/wp/';
		$GLOBALS['wpdb']->document                    = array(
			'branch_sources'         => true,
			'branch_sources_address' => 'example.com:8443/wp',
		);
		self::assertStringContainsString( '<p>On for example.com:8443/wp</p>', $dashboard->render_general_settings_region( true, 'branch_sources' ), 'The line shows the address the setting is bound to, without its scheme or leading www.' );
	}

	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_general_response_source_notice_tracks_translated_settings_hook_prefix(): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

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
					'scope'       => 'branch_sources',
					'token'       => 'token',
					'preferences' => array( 'branch_sources' => '1' ),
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
		self::assertFalse( $dashboard->post_save_general_settings( array( 'scope' => 'prerelease_sources' ) ) );
		self::assertFalse( $dashboard->post_save_general_settings( array( 'scope' => 'downgrades' ) ) );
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
				'[ran-booster] General Settings save finished. {"operation":"save_branch_sources","outcome_code":"failed","state":"paused"}',
				'[ran-booster] General Settings save finished. {"operation":"save_hide_github","outcome_code":"failed"}',
				'[ran-booster] General Settings save finished. {"operation":"save_settings","outcome_code":"invalid_request"}',
				'[ran-booster] General Settings save finished. {"operation":"save_settings","outcome_code":"invalid_request"}',
				'[ran-booster] General Settings save finished. {"operation":"save_settings","outcome_code":"invalid_request"}',
			),
			$entries
		);
	}

	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_turning_branch_sources_off_clears_cached_update_offers_and_logs_pause(): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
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
				'branch_sources'         => true,
				'branch_sources_address' => 'example.com',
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

		// This test defines no delete_site_transient(), so an attempt to clear offers records a partial-save warning (R12).
		self::assertFalse( $save( 'branch_sources' ) );
		self::assertFalse( \RAN\Deployment\PackageSourceGate::allows( 'branch_sources' ) );
		$partial_state = ( new ReflectionProperty( Dashboard::class, 'general_state' ) )->getValue( $dashboard );
		self::assertTrue( is_array( $partial_state ) && true === ( $partial_state['feedback_warning'] ?? null ) );
		$entries = array_column( $capture->snapshot()['entries'], 'line' );
		\RAN\Logging\BoosterLogger::configure_capture( null );
		foreach ( (array) glob( $directory . '/*' ) as $path ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Isolated capture fixture.
			unlink( (string) $path );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Isolated capture fixture.
		rmdir( $directory );
		self::assertStringContainsString( '"operation":"save_branch_sources","outcome_code":"saved","state":"paused"', $entries[0] );
		self::assertStringContainsString( '"step":"clear_update_offers"', $entries[0] );
	}

	public function test_check_now_uses_its_own_nonce_redirects_with_flash_on_success_and_renders_inline_error_on_failure(): void {
		$GLOBALS['ran_booster_feedback_test'] = array(
			'user' => 1,
			'blog' => 1,
			'caps' => array( 'manage_options' ),
			'meta' => array(),
		);
		try {
			$_POST['ran_booster'] = array( 'action' => 'check-core-updates' );
			$dashboard            = $this->createMock( Dashboard::class );
			$dashboard->expects( self::once() )->method( 'post_check_core_updates' )->willReturn( true );
			$dashboard->expects( self::never() )->method( 'post_save_general_settings' );

			try {
				$this->dispatcher( $dashboard, true )->dispatch_post_requests();
				self::fail( 'Successful Core updates check must redirect.' );
			} catch ( SettingsRedirectResponse $redirect ) {
				self::assertSame( 'https://example.test/wp-admin/admin.php?page=ran-booster-settings#ran-booster-general-self_update_discovery', $redirect->url );
			}
			self::assertSame( array( 'ran-booster-check-core-updates' ), $GLOBALS['ran_booster_test_nonce_checks'] );
			self::assertSame( array( 'manage_options', 'update_plugins' ), $GLOBALS['ran_booster_test_capability_checks'] );
			self::assertSame(
				array( 'core_updates_checked' ),
				$GLOBALS['ran_booster_feedback_test']['meta'][1][ \RAN\Admin\Feedback\FeedbackFlash::USER_META_KEY ]['codes'] ?? null
			);

			// Failure stays in the POST response without flash and renders a coded inline error inside Core updates.
			$GLOBALS['ran_booster_feedback_test']['meta'] = array();
			$real_dashboard                               = $this->settings_dashboard( new SettingsPageStorageProvisioner( null ) );
			$this->dispatcher( $real_dashboard, true )->dispatch_post_requests();
			self::assertSame( array(), $GLOBALS['ran_booster_feedback_test']['meta'] );

			$view = $this->general_view( $real_dashboard->get_settings()['data'] );
			self::assertSame(
				1.0,
				$view->evaluate( 'count(//fieldset[legend="Core updates"]//*[@id="ran-booster-check-core-updates-error" and @data-ran-booster-ui-notice and @data-ran-booster-ui-notice-intent="error" and @data-feedback-key="core_updates_check_failed" and @role="alert"])' )
			);
			self::assertSame(
				0.0,
				$view->evaluate( 'count(//*[@id="ran-booster-general-error"])' ),
				'Core update check failure must not render as a top info notice.'
			);
			self::assertSame(
				1.0,
				$view->evaluate( 'count(//form[@id="ran-booster-check-core-updates" and @data-ran-booster-submit-busy]//*[@data-ran-booster-submit-busy-status and @role="status"])' )
			);
			self::assertSame(
				1.0,
				$view->evaluate( 'count(//button[@form="ran-booster-check-core-updates" and @data-ran-booster-busy-label and @data-ran-booster-busy-message])' )
			);
		} finally {
			unset( $GLOBALS['ran_booster_feedback_test'] );
		}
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
			self::assertSame( 1.0, $view->evaluate( 'count(//*[@id="ran-booster-general-error" and contains(@class,"ran-wp-ui-notice") and contains(@class,"is-info")])' ) );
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
		self::assertNull( $overridden['data']['secrets_storage_error'] );

		// Explicit failure key preserves action attribution even when result code uses another prefix (e.g. wp_config_unavailable).
		$dashboard->set_secrets_storage_provisioning_result(
			SecretsStorageProvisioningResult::manual_required( 'wp_config_unavailable', 'wp-config.php could not be updated.' ),
			'storage_adopt_failed'
		);
		self::assertSame(
			array(
				'key'     => 'storage_adopt_failed',
				'message' => 'wp-config.php could not be updated.',
			),
			$dashboard->get_settings()['data']['secrets_storage_error']
		);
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
					'branch_sources' => array(
						'plugin' => 1,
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

	public function test_locked_switches_omit_hidden_zero_inputs_and_htmx_numeric_errors_omit_autofocus(): void {
		$switch   = static fn ( bool $value, string $source = 'default', bool $locked = false, ?string $error = null ): array => array(
			'value'  => $value,
			'source' => $source,
			'locked' => $locked,
			'error'  => $error,
		);
		$bindings = array(
			'general_settings'       => array(
				'hide_github'               => $switch( true, 'saved', false ),
				'self_update_discovery'     => $switch( false, 'code', true ),
				'branch_sources'            => $switch( false, 'code', true, 'invalid_code' ),
				'deployment_failure_emails' => $switch( false, 'code', true ),
				'history_rows'              => array(
					'value'  => 2000,
					'source' => 'code',
					'locked' => true,
					'error'  => 'invalid_code',
				),
				'history_days'              => array(
					'value'  => 30,
					'source' => 'default',
					'locked' => false,
					'error'  => null,
				),
				'max_download_bytes'        => array(
					'value'  => 52428800,
					'source' => 'default',
					'locked' => false,
					'error'  => null,
				),
			),
			'general_tokens'         => array(
				'numeric'                   => 'numeric-token',
				'deployment_failure_emails' => 'email-token',
			),
			'general_scope'          => 'all',
			'general_token'          => 'token',
			'general_feedback'       => 'Settings were not saved.',
			'general_errors'         => array( 'history_days' => 'Invalid' ),
			'general_attempted'      => array( 'history_days' => 'abc' ),
			'general_failed_scope'   => 'numeric',
			'general_save_succeeded' => null,
			'github_visibility'      => array(
				'eligible' => true,
				'hidden'   => false,
				'reason'   => '',
			),
			'core_update_status'     => array(),
			'check_available'        => false,
			'native_update_url'      => null,
			'development_site'       => false,
			'site_address'           => 'example.com/wp',
		);

		$xpath = $this->general_view( $bindings );
		// Unlocked switch keeps hidden 0 fallback; code-locked switches omit hidden 0 fallback and disable inputs.
		self::assertSame( 1.0, $xpath->evaluate( 'count(//input[@type="hidden" and @name="ran_booster[preferences][hide_github]" and @value="0"])' ) );
		foreach ( array( 'self_update_discovery', 'branch_sources', 'deployment_failure_emails' ) as $locked_key ) {
			self::assertSame( 0.0, $xpath->evaluate( 'count(//input[@type="hidden" and @name="ran_booster[preferences][' . $locked_key . ']"])' ), $locked_key );
		}
		// Locked invalid numeric field must not receive autofocus; autofocus lands on first unlocked invalid field.
		self::assertSame( 1.0, $xpath->evaluate( 'count(//input[@id="ran-booster-history-rows" and @disabled and @aria-invalid="true" and not(@autofocus)])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//input[@id="ran-booster-history-days" and @aria-invalid="true" and @autofocus])' ) );

		// HTMX responses omit autofocus so settling cannot steal focus.
		$_SERVER['HTTP_HX_REQUEST'] = 'true';
		try {
			$htmx_xpath = $this->general_view( $bindings );
			self::assertSame( 0.0, $htmx_xpath->evaluate( 'count(//*[@autofocus])' ) );
		} finally {
			unset( $_SERVER['HTTP_HX_REQUEST'] );
		}

		// Dispatcher accepts deployment_failure_emails scope with manage_options + nonce verification.
		$_SERVER['HTTP_HX_REQUEST'] = 'true';
		$_POST['_wpnonce']          = wp_create_nonce( 'ran-booster-save-general-settings' );
		$_POST['ran_booster']       = array(
			'action'      => 'save-general-settings',
			'scope'       => 'deployment_failure_emails',
			'token'       => 'email-token',
			'preferences' => array( 'deployment_failure_emails' => '0' ),
		);
		$dashboard                  = $this->createMock( Dashboard::class );
		$dashboard->expects( self::once() )->method( 'post_save_general_settings' )->willReturn( true );
		try {
			$this->dispatcher( $dashboard, true )->dispatch_post_requests();
			self::fail( 'Enhanced response must terminate the request.' );
		} catch ( SettingsEnhancedResponse $response ) {
			self::assertTrue( $response->saved );
		} finally {
			unset( $_SERVER['HTTP_HX_REQUEST'], $_POST['_wpnonce'] );
		}
		self::assertSame( array( 'ran-booster-save-general-settings' ), $GLOBALS['ran_booster_test_nonce_checks'] );
	}

	public function test_mutable_release_auto_updates_description_documents_all_waived_checks(): void {
		$xpath = $this->general_view(
			array(
				'general_settings'       => array(
					'mutable_release_auto_updates' => array(
						'value'  => false,
						'source' => 'default',
						'locked' => false,
						'error'  => null,
					),
				),
				'general_tokens'         => array(
					'mutable_release_auto_updates' => 'mutable-token',
				),
				'general_scope'          => 'mutable_release_auto_updates',
				'general_token'          => 'token',
				'general_feedback'       => null,
				'general_errors'         => array(),
				'general_attempted'      => array(),
				'general_failed_scope'   => null,
				'general_save_succeeded' => null,
				'github_visibility'      => array(
					'eligible' => true,
					'hidden'   => false,
					'reason'   => '',
				),
				'core_update_status'     => array(),
				'check_available'        => false,
				'native_update_url'      => null,
				'development_site'       => false,
				'site_address'           => 'example.com/wp',
			)
		);

		$description = trim( (string) $xpath->evaluate( 'string(//p[@id="ran-booster-mutable-release-auto-updates-description"])' ) );
		self::assertStringContainsString( 'Lets Automatic install releases whose files can still be changed after they’re published.', $description );
		self::assertStringContainsString( 'Read the risk first', $description );
		$risk_href = (string) $xpath->evaluate( 'string(//p[@id="ran-booster-mutable-release-auto-updates-description"]/a/@href)' );
		self::assertStringContainsString( 'admin.php?page=ran-booster&tab=documentation#ran-booster-automatic-release-updates', $risk_href );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads local view template file in unit test.
		$docs_source = (string) file_get_contents( dirname( __DIR__, 2 ) . '/views/documentation.php' );
		self::assertStringContainsString( 'id="ran-booster-automatic-release-updates"', $docs_source );
		self::assertStringContainsString( 'so its files can’t be replaced', $docs_source );
		self::assertStringContainsString( 'exact commit', $docs_source );
		self::assertStringContainsString( 'ZIP’s SHA-256', $docs_source );
		self::assertStringContainsString( 'vouch for the release', $docs_source );
		self::assertStringContainsString( 'turns itself off if the site’s address changes', $docs_source );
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

	public function test_settings_card_is_one_shared_mechanism_with_the_installation_cards(): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local view contract inspection.
		$card = (string) file_get_contents( dirname( __DIR__, 2 ) . '/views/settings-card.php' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local view contract inspection.
		$entry = (string) file_get_contents( dirname( __DIR__, 2 ) . '/views/troubleshooting-installation-entry.php' );
		foreach ( array( 'data-ran-booster-ui-disclosure-density="prominent"', 'data-ran-booster-ui-disclosure-fallback', 'data-ran-booster-ui-disclosure-heading', 'data-ran-booster-ui-disclosure-meta', 'data-ran-booster-ui-disclosure-content' ) as $hook ) {
			self::assertStringContainsString( $hook, $card, $hook );
			self::assertStringContainsString( $hook, $entry, $hook );
		}
	}

	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_no_js_numeric_post_rejection_renders_per_field_validity_indicators_and_autofocus(): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		$GLOBALS['ran_booster_general_preference_raw'] = 'a:0:{}';
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Controlled option boundary for no-JS POST validation proof.
		$GLOBALS['wpdb'] = new class() {
			public string $options    = 'wp_options';
			public string $last_error = '';
			public function prepare( string $query, mixed ...$arguments ): string {
				unset( $arguments );
				return $query;
			}
			public function get_var(): string {
				return 'a:0:{}';
			}
			/** @return list<object> */
			public function get_results(): array {
				return array();
			}
			public function query( string $query ): bool {
				unset( $query );
				return true;
			}
		};
		$store           = new GeneralPreferenceStore();
		$dashboard       = $this->settings_dashboard( new SettingsPageStorageProvisioner( null ) );
		( new ReflectionProperty( Dashboard::class, 'github_visibility' ) )->setValue( $dashboard, new \RAN\Admin\GitHubVisibility( $store, null, $GLOBALS['wpdb'] ) );

		$saved = $dashboard->post_save_general_settings(
			array(
				'scope'       => 'numeric',
				'token'       => $store->view_snapshot()['tokens']['numeric'],
				'preferences' => array(
					'history_rows'     => '',
					'history_days'     => '30',
					'max_download_mib' => '999',
				),
			)
		);
		self::assertFalse( $saved );

		$data = $dashboard->get_settings()['data'];
		self::assertFalse( $data['general_save_level_error'] );
		$xpath = $this->general_view( $data );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//form[@data-ran-booster-settings-scope="numeric" and @novalidate and not(contains(@action, "#"))])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//input[@id="ran-booster-history-rows" and @value="" and @aria-invalid="true" and @aria-describedby="ran-booster-history-rows-error ran-booster-history-help" and @autofocus])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//p[@id="ran-booster-history-rows-error" and not(@hidden) and span="Enter a whole number from 200 to 100,000."])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//input[@id="ran-booster-history-days" and @value="30" and not(@aria-invalid) and not(@autofocus)])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//input[@id="ran-booster-max-download-mib" and @value="999" and @aria-invalid="true" and @aria-describedby="ran-booster-max-download-mib-error ran-booster-max-download-mib-help" and not(@autofocus)])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//p[@id="ran-booster-max-download-mib-error" and not(@hidden) and span="Enter a number from 1 to under 512 MiB."])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//div[@id="ran-booster-general-numeric-error" and not(@hidden) and @role="alert" and @data-ran-booster-field-summary-only and not(@data-ran-booster-save-level-error)]//ul[@data-ran-booster-field-error-summary])' ) );
		self::assertSame( 2.0, $xpath->evaluate( 'count(//ul[@data-ran-booster-field-error-summary]/li/a)' ) );
	}

	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_db_transaction_failure_keeps_save_level_notice_visible_alongside_one_or_two_invalid_numeric_fields(): void {
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Controlled option boundary where START TRANSACTION fails.
		$GLOBALS['wpdb'] = new class() {
			public string $options    = 'wp_options';
			public string $last_error = '';
			public function prepare( string $query, mixed ...$arguments ): string {
				unset( $arguments );
				return $query;
			}
			public function get_var(): string {
				return 'a:0:{}';
			}
			public function query( string $query ): bool {
				return 'START TRANSACTION' !== $query;
			}
		};
		$store           = new GeneralPreferenceStore();
		$token           = $store->view_snapshot()['tokens']['numeric'];

		// Case 1: DB transaction failure alongside 1 invalid numeric field.
		$dashboard_one = $this->settings_dashboard( new SettingsPageStorageProvisioner( null ) );
		( new ReflectionProperty( Dashboard::class, 'github_visibility' ) )->setValue( $dashboard_one, new \RAN\Admin\GitHubVisibility( $store, null, $GLOBALS['wpdb'] ) );
		self::assertFalse(
			$dashboard_one->post_save_general_settings(
				array(
					'scope'       => 'numeric',
					'token'       => $token,
					'preferences' => array(
						'history_rows'     => '50',
						'history_days'     => '30',
						'max_download_mib' => '50',
					),
				)
			)
		);
		$data_one = $dashboard_one->get_settings()['data'];
		self::assertTrue( $data_one['general_save_level_error'] );
		$xpath_one = $this->general_view( $data_one );
		self::assertSame( 1.0, $xpath_one->evaluate( 'count(//div[@id="ran-booster-general-numeric-error" and not(@hidden) and @role="alert" and @data-ran-booster-save-level-error and not(@data-ran-booster-field-summary-only)])' ) );
		self::assertSame( 1.0, $xpath_one->evaluate( 'count(//p[@id="ran-booster-history-rows-error" and not(@hidden)])' ) );

		// Case 2: DB transaction failure alongside 2 invalid numeric fields.
		$dashboard_two = $this->settings_dashboard( new SettingsPageStorageProvisioner( null ) );
		( new ReflectionProperty( Dashboard::class, 'github_visibility' ) )->setValue( $dashboard_two, new \RAN\Admin\GitHubVisibility( $store, null, $GLOBALS['wpdb'] ) );
		self::assertFalse(
			$dashboard_two->post_save_general_settings(
				array(
					'scope'       => 'numeric',
					'token'       => $token,
					'preferences' => array(
						'history_rows'     => '',
						'history_days'     => '30',
						'max_download_mib' => '999',
					),
				)
			)
		);
		$data_two = $dashboard_two->get_settings()['data'];
		self::assertTrue( $data_two['general_save_level_error'] );
		$xpath_two = $this->general_view( $data_two );
		self::assertSame( 1.0, $xpath_two->evaluate( 'count(//div[@id="ran-booster-general-numeric-error" and not(@hidden) and @role="alert" and @data-ran-booster-save-level-error and not(@data-ran-booster-field-summary-only)]//ul[@data-ran-booster-field-error-summary])' ) );
		self::assertSame( 2.0, $xpath_two->evaluate( 'count(//ul[@data-ran-booster-field-error-summary]/li/a)' ) );
		self::assertSame( 1.0, $xpath_two->evaluate( 'count(//p[@id="ran-booster-history-rows-error" and not(@hidden)])' ) );
		self::assertSame( 1.0, $xpath_two->evaluate( 'count(//p[@id="ran-booster-max-download-mib-error" and not(@hidden)])' ) );
	}

	public function test_enhanced_general_save_reports_only_full_success(): void {
		$_SERVER['HTTP_HX_REQUEST'] = 'true';
		$_POST['_wpnonce']          = wp_create_nonce( 'ran-booster-save-general-settings' );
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

	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_native_general_save_redirect_uses_network_admin_url_on_multisite_and_admin_url_on_single_site(): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

		$_POST['ran_booster'] = array(
			'action'      => 'save-general-settings',
			'token'       => 'token',
			'preferences' => array(),
		);
		try {
			foreach ( array(
				false => 'https://example.test/wp-admin/admin.php?page=ran-booster-settings&general_saved=1#ran-booster-general-heading',
				true  => 'https://example.test/wp-admin/network/admin.php?page=ran-booster-settings&general_saved=1#ran-booster-general-heading',
			) as $is_multisite => $expected_url ) {
				$GLOBALS['ran_booster_package_view_multisite'] = (bool) $is_multisite;
				$dashboard                                     = $this->createMock( Dashboard::class );
				$dashboard->expects( self::once() )->method( 'post_save_general_settings' )->willReturn( true );
				try {
					$this->dispatcher( $dashboard, true )->dispatch_post_requests();
					self::fail( 'A saved native General Settings POST must redirect.' );
				} catch ( SettingsRedirectResponse $redirect ) {
					self::assertSame( $expected_url, $redirect->url );
				}
			}
		} finally {
			unset( $GLOBALS['ran_booster_package_view_multisite'] );
		}
	}

	public function test_enhanced_general_save_expired_nonce_and_capability_refusal(): void {
		$_SERVER['HTTP_HX_REQUEST'] = 'true';
		$_POST['_wpnonce']          = 'expired-nonce';
		$_POST['ran_booster']       = array(
			'action'      => 'save-general-settings',
			'scope'       => 'numeric',
			'token'       => 'token',
			'preferences' => array(),
		);
		$dashboard                  = $this->createMock( Dashboard::class );
		$dashboard->expects( self::never() )->method( 'post_save_general_settings' );
		$dashboard->expects( self::once() )
			->method( 'record_general_settings_failure' )
			->with( 'numeric', 'Your session expired. Reload the page and try again.' );
		try {
			$this->dispatcher( $dashboard, true )->dispatch_post_requests();
			self::fail( 'An expired HTMX general settings save must terminate with a failure fragment.' );
		} catch ( SettingsEnhancedResponse $response ) {
			self::assertFalse( $response->saved );
		} finally {
			unset( $_SERVER['HTTP_HX_REQUEST'] );
		}
		self::assertSame( array(), $GLOBALS['ran_booster_test_nonce_checks'] );

		// Capability failure over HTMX keeps its permission denial and never claims an expired session.
		$_SERVER['HTTP_HX_REQUEST']               = 'true';
		$GLOBALS['ran_booster_test_capabilities'] = array( 'manage_options' => false );
		try {
			$this->dispatcher( $this->createStub( Dashboard::class ), true )->dispatch_post_requests();
			self::fail( 'A capability failure must terminate before nonce verification.' );
		} catch ( \RuntimeException $denied ) {
			self::assertSame( 'You cannot perform this Settings action.', $denied->getMessage() );
		} finally {
			unset( $_SERVER['HTTP_HX_REQUEST'], $GLOBALS['ran_booster_test_capabilities'] );
		}
	}

	/** @param list<\RAN\Plugin> $plugins */
	private function settings_dashboard( SecretsStorageProvisioner $storage, array $plugins = array() ): SettingsPageDashboard {
		$secrets    = $this->createStub( SecretsFile::class );
		$plugin_rep = new class( $plugins ) extends PluginRepository {
			/** @param list<\RAN\Plugin> $packages */
			public function __construct( private array $packages ) {}
			public function all_booster_plugins(): array {
				return $this->packages;
			}
		};
		$theme_rep  = new class() extends ThemeRepository {
			public function __construct() {}
			public function all_booster_themes(): array {
				return array();
			}
		};

		return new SettingsPageDashboard(
			$this->createStub( \RAN\Storage\Database::class ),
			$plugin_rep,
			$this->createStub( \RAN\Booster::class ),
			$theme_rep,
			new \RAN\Admin\ProviderSettingsPresenter( new ProviderRegistry(), $secrets, new \RAN\Storage\CredentialUsageReader() ),
			new \RAN\Troubleshooting\TroubleshootingService(
				new \RAN\Troubleshooting\LocalTroubleshootingService( $secrets ),
				new ProviderRegistry()
			),
			secrets_storage: $storage,
			general_preferences: new GeneralPreferenceStore()
		);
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

	/** @return array<string, array{mixed, bool, string, bool, bool, list<string>, list<string>}> */
	public static function download_limit_display_cases(): array {
		return array(
			'unset default'    => array( null, false, '50', false, false, array( '200 MiB', '52428800' ), array( 'Invalid; archive downloads blocked' ) ),
			'valid constant'   => array( 20 * 1024 * 1024, true, '20', true, false, array( '80 MiB', '20971520' ), array( 'Invalid; archive downloads blocked' ) ),
			'invalid constant' => array( false, true, '', true, true, array( 'Invalid; archive downloads blocked', 'Download limit: unavailable (invalid constant).' ), array( '200 MiB', 'About branch package limits', 'cannot be calculated on this host', '52428800', 'Download limit: 50 MiB.' ) ),
		);
	}

	/**
	 * @param list<string> $contains
	 * @param list<string> $excludes
	 */
	#[DataProvider( 'download_limit_display_cases' )]
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_download_limit_projection_renders_active_or_blocked_state(
		mixed $constant,
		bool $define_constant,
		string $expected_value,
		bool $disabled,
		bool $invalid,
		array $contains,
		array $excludes
	): void {
		if ( $define_constant ) {
			define( 'RAN_BOOSTER_MAX_DOWNLOAD_BYTES', $constant );
		}

		$xpath = $this->general_view(
			array(
				'general_settings'         => ( new GeneralPreferenceStore() )->projection(),
				'general_tokens'           => array( 'numeric' => 'token' ),
				'general_errors'           => array(),
				'general_attempted'        => array(),
				'general_scope'            => 'numeric',
				'general_save_succeeded'   => $invalid ? false : null,
				'general_feedback'         => $invalid ? 'Settings could not be saved.' : null,
				'general_failed_scope'     => $invalid ? 'numeric' : null,
				'general_save_level_error' => $invalid,
				'github_visibility'        => array(
					'eligible' => true,
					'hidden'   => false,
					'reason'   => '',
				),
				'core_update_status'       => array(),
			)
		);
		$html  = (string) $xpath->document->saveHTML();

		self::assertSame( $expected_value, (string) $xpath->evaluate( 'string(//input[@id="ran-booster-max-download-mib"]/@value)' ) );
		self::assertSame( $disabled ? 1.0 : 0.0, $xpath->evaluate( 'count(//input[@id="ran-booster-max-download-mib" and @disabled])' ) );
		self::assertSame( $invalid ? 1.0 : 0.0, $xpath->evaluate( 'count(//input[@id="ran-booster-max-download-mib" and @aria-invalid="true"])' ) );
		self::assertSame( $invalid ? 1.0 : 0.0, $xpath->evaluate( 'count(//p[@id="ran-booster-max-download-mib-error" and not(@hidden)])' ) );
		foreach ( $contains as $expected ) {
			self::assertStringContainsString( $expected, $html );
		}
		foreach ( $excludes as $forbidden ) {
			self::assertStringNotContainsString( $forbidden, $html );
		}
	}

	/** @return iterable<string, array{array<string, bool>, bool, string, string}> */
	public static function branch_sources_blocked_provider(): iterable {
		yield 'missing update_plugins' => array(
			array(
				'manage_options' => true,
				'update_plugins' => false,
				'update_themes'  => true,
			),
			false,
			'You cannot perform this Settings action.',
			'Changing branch sources requires permission to update plugins and themes.',
		);
		yield 'missing update_themes' => array(
			array(
				'manage_options' => true,
				'update_plugins' => true,
				'update_themes'  => false,
			),
			false,
			'You cannot perform this Settings action.',
			'Changing branch sources requires permission to update plugins and themes.',
		);
		yield 'file mods disabled' => array(
			array(
				'manage_options' => true,
				'update_plugins' => true,
				'update_themes'  => true,
			),
			true,
			'This site does not allow file changes, so Booster cannot change branch sources.',
			'This site does not allow file changes, so branch sources cannot be changed here.',
		);
	}

	/** @param array<string, bool> $capabilities */
	#[DataProvider( 'branch_sources_blocked_provider' )]
	public function test_branch_sources_toggle_requires_update_capabilities_and_allows_other_general_settings(
		array $capabilities,
		bool $file_mods_disabled,
		string $expected_die_message,
		string $expected_unavailable_text
	): void {
		$GLOBALS['ran_booster_test_capabilities']                = $capabilities;
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = ! $file_mods_disabled;
		$GLOBALS['ran_booster_diagnostic_policy_allowed']        = ! $file_mods_disabled;
		$GLOBALS['ran_booster_test_environment_type']            = 'production';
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
			$dashboard = $this->createMock( Dashboard::class );
			$dashboard->expects( self::never() )->method( 'post_save_general_settings' );
			$_POST['ran_booster'] = array(
				'action'      => 'save-general-settings',
				'scope'       => 'branch_sources',
				'token'       => 'tok',
				'preferences' => array( 'branch_sources' => '1' ),
			);
			try {
				$this->dispatcher( $dashboard )->dispatch_post_requests();
				self::fail( 'Expected wp_die for blocked branch_sources save.' );
			} catch ( \RuntimeException $exception ) {
				self::assertSame( $expected_die_message, $exception->getMessage() );
			}

			// Direct Dashboard::post_save_general_settings() also refuses branch_sources mutation.
			$store     = new GeneralPreferenceStore();
			$real_dash = $this->settings_dashboard( new SettingsPageStorageProvisioner( null ) );
			( new ReflectionProperty( Dashboard::class, 'github_visibility' ) )->setValue( $real_dash, new \RAN\Admin\GitHubVisibility( $store, null, new \stdClass() ) );
			self::assertFalse(
				$real_dash->post_save_general_settings(
					array(
						'scope'       => 'branch_sources',
						'token'       => 'tok',
						'preferences' => array( 'branch_sources' => '1' ),
					)
				)
			);

			// Rendered control is disabled with the matching reason and no hidden 0 fallback input.
			$html = $real_dash->render_general_settings_region( false, 'branch_sources' );
			self::assertMatchesRegularExpression( '/<input id="ran-booster-branch-sources" [^>]*disabled="disabled"/', $html );
			self::assertMatchesRegularExpression( '/<button id="ran-booster-save-branch_sources" [^>]*disabled="disabled"/', $html );
			self::assertStringNotContainsString( 'name="ran_booster[preferences][branch_sources]" value="0"', $html );
			self::assertStringContainsString( $expected_unavailable_text, $html );

			// Non-mutation general settings remain saveable for manage_options users.
			$other_dash = $this->createMock( Dashboard::class );
			$other_dash->expects( self::once() )->method( 'post_save_general_settings' )->willReturn( true );
			$_POST['ran_booster'] = array(
				'action'      => 'save-general-settings',
				'scope'       => 'deployment_failure_emails',
				'token'       => 'tok',
				'preferences' => array( 'deployment_failure_emails' => '0' ),
			);
			try {
				$this->dispatcher( $other_dash, true )->dispatch_post_requests();
				self::fail( 'Expected redirect for non-mutation general setting.' );
			} catch ( SettingsRedirectResponse $redirect ) {
				self::assertStringContainsString( 'general_saved=1', $redirect->url );
			}
		} finally {
			if ( null === $previous_wpdb ) {
				unset( $GLOBALS['wpdb'] );
			} else {
				// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore prior test wpdb double.
				$GLOBALS['wpdb'] = $previous_wpdb;
			}
			unset( $GLOBALS['ran_booster_package_mutation_guard_file_mods'], $GLOBALS['ran_booster_diagnostic_policy_allowed'], $GLOBALS['ran_booster_test_environment_type'] );
		}
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- The renderer spy and status double keep the fixed Settings cache contract local to this route test.
final class SettingsPageDashboard extends Dashboard {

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
	protected function redirect_to( string $url ): never {
		throw new SettingsRedirectResponse( $url );
	}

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

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Local redirect sentinel.
final class SettingsRedirectResponse extends \RuntimeException {
	public function __construct( public readonly string $url ) {
		parent::__construct( 'Redirected.' );
	}
}
