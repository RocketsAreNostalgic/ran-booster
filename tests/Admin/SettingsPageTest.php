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
		self::assertSame( 5.0, $xpath->evaluate( 'count(//form[@data-ran-booster-settings-scope]/div[@data-ran-booster-ui-notice and @data-ran-booster-admin-mutation-error]/div[@data-ran-booster-ui-notice-content][p[@data-ran-booster-ui-notice-primary] and p[@data-ran-booster-ui-notice-detail]])' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(//*[@data-ran-booster-ui-notice-mount])' ) );
		// Each scope error host is a static public Notice: core's notice classes stay, the content host is the
		// Notice description, and the decorative error icon follows it. Nothing announces through Notice.List.
		self::assertSame( 5.0, $xpath->evaluate( 'count(//form[@data-ran-booster-settings-scope]/div[@data-ran-booster-admin-mutation-error and @class="notice notice-error inline ran-wp-ui-notice ran-wp-ui-box-sizing is-error"][count(*)=2]/*[1][self::div and @class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" and @data-ran-booster-ui-notice-content]/following-sibling::*[1][local-name()="svg" and @class="ran-wp-ui-notice__icon" and @aria-hidden="true" and @focusable="false"])' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(//*[@data-wp-ui-notice-politeness or @data-wp-ui-notice-list])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//form[@data-ran-booster-settings-scope="hide_github"]/div[not(@role) and not(@data-ran-booster-general-failed)]//p[@id="ran-booster-hide-github-error" and @data-ran-booster-ui-notice-field and @data-ran-booster-ui-notice-request-field and text()="Hide GitHub UI: Invalid selection."])' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(//form[@data-ran-booster-settings-scope="hide_github"]//*[@role="alert"])' ) );

		self::assertSame( 1.0, $xpath->evaluate( 'count(//*[@id="ran-booster-general-region"]/div[@id="ran-booster-general-heading"]/details/div[@data-ran-booster-ui-disclosure-content]//*[@id="ran-booster-general-hide_github"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//*[@id="ran-booster-general-region"]/div[@id="ran-booster-general-heading"]/details/div[@data-ran-booster-ui-disclosure-content]//*[@id="ran-booster-general-self_update_discovery"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//*[@id="ran-booster-general-region"]/div[@id="ran-booster-limits-heading"]/details/div[@data-ran-booster-ui-disclosure-content]//*[@id="ran-booster-general-numeric"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//*[@id="ran-booster-general-region"]/div[@id="ran-booster-limits-heading"]/details/div[@data-ran-booster-ui-disclosure-content]//button[@id="ran-booster-save-numeric-bottom"])' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(//*[@id="ran-booster-general-region"]/div[@id="ran-booster-general-heading"]/details/div[@data-ran-booster-ui-disclosure-content]//button[@type="submit" and not(@data-ran-booster-toggle-save) and not(@form)])' ) );

		self::assertSame( 1.0, $xpath->evaluate( 'count(//fieldset[legend="Appearance"]//span[@data-ran-booster-ui-switch-fallback]//input[@id="ran-booster-hide-github" and @type="checkbox" and @role="switch" and @checked and @aria-invalid="true" and @aria-describedby="ran-booster-hide-github-help ran-booster-hide-github-error"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//*[@id="ran-booster-hide-github-help"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//*[@id="ran-booster-hide-github-error"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//fieldset[legend="Core updates"]//span[@data-ran-booster-ui-switch-fallback]//input[@id="ran-booster-self-update-discovery" and @role="switch" and @disabled and not(@checked) and @aria-describedby="ran-booster-self-update-discovery-help"])' ) );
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
		self::assertSame( 4.0, $xpath->evaluate( 'count(//span[@data-ran-booster-toggle-status and @data-ran-booster-badge and @data-ran-booster-badge-intent and @role="status" and contains(@class, "ran-wp-ui-badge") and not(*)])' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(//span[@data-ran-booster-toggle-status]/span)' ) );
		foreach ( array( 'ran-booster-hide-github', 'ran-booster-self-update-discovery' ) as $switch_id ) {
			self::assertSame( 1.0, $xpath->evaluate( 'count(//label[@for="' . $switch_id . '"])' ), 'Each switch keeps exactly one label[for].' );
			self::assertSame( 1.0, $xpath->evaluate( 'count(//label[@id="' . $switch_id . '-label" and @for="' . $switch_id . '"]/following-sibling::div[contains(@class, "ran-booster-settings__switch-row")][1]/span[@data-ran-booster-ui-switch="general-preference"]/span[@data-ran-booster-ui-switch-fallback and not(@hidden)]/input[@id="' . $switch_id . '" and @aria-labelledby="' . $switch_id . '-label"])' ) );
			self::assertSame( 1.0, $xpath->evaluate( 'count(//input[@id="' . $switch_id . '"]/parent::span/parent::span[@data-ran-booster-ui-switch="general-preference"]/following-sibling::span[@data-ran-booster-toggle-status and @role="status"])' ) );
			self::assertSame( 1.0, $xpath->evaluate( 'count(//input[@id="' . $switch_id . '"]/parent::span/following-sibling::span[@data-ran-booster-ui-switch-mount and not(node())])' ) );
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
			'Branch sources'  => array( 'RAN_BOOSTER_ALLOW_BRANCH_SOURCES' ),
			'Notifications'   => array( 'RAN_BOOSTER_DEPLOYMENT_FAILURE_EMAILS' ),
			'History'         => array( 'RAN_BOOSTER_HISTORY_ROWS', 'RAN_BOOSTER_HISTORY_DAYS' ),
			'Download limits' => array( 'RAN_BOOSTER_MAX_DOWNLOAD_BYTES' ),
		) as $legend => $constants ) {
			self::assertSame( 1.0, $xpath->evaluate( 'count(//fieldset[legend="' . $legend . '"]/div[@class="ran-booster-settings__configuration" and @data-ran-booster-ui-disclosure="settings-configuration" and @data-ran-booster-ui-disclosure-density="compact"]/details[@data-ran-booster-ui-disclosure-fallback and not(@open) and summary="Configuration constants" and div[@data-ran-booster-ui-disclosure-content]])' ) );
			foreach ( $constants as $constant ) {
				self::assertSame( 1.0, $xpath->evaluate( 'count(//fieldset[legend="' . $legend . '"]/div[@class="ran-booster-settings__configuration" and @data-ran-booster-ui-disclosure="settings-configuration" and @data-ran-booster-ui-disclosure-density="compact"]/details//code[text()="' . $constant . '"])' ) );
			}
		}
		self::assertSame( 6.0, $xpath->evaluate( 'count(//div[@class="ran-booster-settings__configuration" and @data-ran-booster-ui-disclosure="settings-configuration" and @data-ran-booster-ui-disclosure-density="compact"]/details[@data-ran-booster-ui-disclosure-fallback and not(@open) and summary="Configuration constants" and div[@data-ran-booster-ui-disclosure-content]])' ) );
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
		self::assertStringContainsString( 'id="ran-booster-general-error" class="notice notice-info inline ran-wp-ui-notice ran-wp-ui-box-sizing is-error" data-ran-booster-admin-mutation-error data-feedback-key="general_settings_all" role="alert" tabindex="-1" data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="error"><div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content>', $failed );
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

	public function test_branch_sources_switch_saves_on_its_own_scope_and_explains_its_state(): void {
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
			),
			'general_tokens'     => array(
				'branch_sources' => 'branch-token',
			),
			'development_site'   => false,
			'site_address'       => 'example.com:8443/wp',
			'paused_counts'      => array(
				'branch_sources' => array(
					'plugin' => 1,
					'theme'  => 0,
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
		self::assertSame( 1.0, $xpath->evaluate( 'count(//div[@id="ran-booster-general-heading"]' . $form( 'branch_sources' ) . '/fieldset[@class="ran-booster-settings__group" and legend="Branch sources"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $form( 'branch_sources' ) . '[input[@name="ran_booster[action]" and @value="save-general-settings"] and input[@name="ran_booster[scope]" and @value="branch_sources"] and input[@name="ran_booster[token]" and @value="branch-token"] and fieldset/input[@type="hidden" and @name="ran_booster[preferences][branch_sources]" and @value="0"]])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $form( 'branch_sources' ) . '/fieldset/label[@id="ran-booster-branch-sources-label" and @for="ran-booster-branch-sources" and .="Allow branch sources"]/following-sibling::div[1]/span[@data-ran-booster-ui-switch="general-preference"]/span[@data-ran-booster-ui-switch-fallback]/input[@id="ran-booster-branch-sources" and @type="checkbox" and @role="switch" and @name="ran_booster[preferences][branch_sources]" and @value="1" and not(@disabled) and not(@aria-invalid) and @aria-describedby="ran-booster-branch-sources-help"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $form( 'branch_sources' ) . '//button[@id="ran-booster-save-branch_sources" and @type="submit" and @data-ran-booster-toggle-save and not(@disabled)])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $form( 'branch_sources' ) . '/div[@data-ran-booster-admin-mutation-error and @hidden])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $form( 'branch_sources' ) . '//details//code[text()="RAN_BOOSTER_ALLOW_BRANCH_SOURCES"])' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(//*[@id="ran-booster-general-prerelease_sources"] | //*[@id="ran-booster-general-downgrades"])' ), 'Retired switches are absent.' );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//input[@id="ran-booster-branch-sources" and @checked])' ) );
		self::assertSame( 'On for example.com:8443/wp', $help( $xpath, 'ran-booster-branch-sources' ) );
		self::assertSame( 'On', trim( (string) $xpath->evaluate( 'string(' . $form( 'branch_sources' ) . '//span[@data-ran-booster-toggle-status])' ) ) );
		$paused = '/fieldset/p[@class="description" and starts-with(., "Paused:")]';
		self::assertSame( 1.0, $xpath->evaluate( 'count(//p[@class="description" and starts-with(., "Paused:")])' ) );
		self::assertSame( 'Paused: 1 plugin', (string) $xpath->evaluate( 'string(' . $form( 'branch_sources' ) . $paused . ')' ), 'A zero part is dropped.' );
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $form( 'branch_sources' ) . $paused . '/a[contains(@href, "page=ran-booster-plugins&attention=paused") and .="1 plugin"])' ) );
		self::assertSame(
			1.0,
			$xpath->evaluate( 'count(' . $form( 'branch_sources' ) . '/fieldset/div[@id="ran-booster-branch-sources-help"]/following-sibling::*[1][self::p and @class="description" and starts-with(., "Paused:")]/following-sibling::*[1][self::div and @class="ran-booster-settings__configuration"])' ),
			'The Paused line sits directly below the status line and above Configuration constants.'
		);
		$bindings['paused_counts']['branch_sources']['plugin'] = 0;
		$xpath = $this->general_view( $bindings );
		self::assertSame( 0.0, $xpath->evaluate( 'count(' . $form( 'branch_sources' ) . $paused . ')' ), 'Nothing paused by a switch shows no line.' );
		$bindings['paused_counts']['branch_sources']['plugin'] = 1;

		$bindings['general_settings']['branch_sources'] = $switch( false, 'saved', 'address_changed' );
		$xpath = $this->general_view( $bindings );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//input[@id="ran-booster-branch-sources" and not(@checked)])' ) );
		self::assertSame( 'Turned off: the site address changed.', $help( $xpath, 'ran-booster-branch-sources' ), 'A copied database explains itself instead of raising an error.' );
		self::assertSame( 'warning', $xpath->evaluate( 'string(//*[@id="ran-booster-branch-sources-help"]/@data-ran-booster-ui-notice-intent)' ), 'A lapsed Branch sources notice renders with warning intent.' );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//*[@id="ran-booster-branch-sources-help" and contains(concat(" ", normalize-space(@class), " "), " notice-warning ") and contains(concat(" ", normalize-space(@class), " "), " is-warning ")])' ) );
		self::assertSame( 'Off', trim( (string) $xpath->evaluate( 'string(' . $form( 'branch_sources' ) . '//span[@data-ran-booster-toggle-status])' ) ) );
		self::assertSame(
			1.0,
			$xpath->evaluate( 'count(' . $form( 'branch_sources' ) . '/fieldset/div[@id="ran-booster-branch-sources-help"]/following-sibling::*[1][self::p and @class="description" and starts-with(., "Paused:")]/following-sibling::*[1][self::div and @class="ran-booster-settings__configuration"])' ),
			'A lapsed Branch sources switch keeps the Paused line directly below the warning notice and above Configuration constants.'
		);

		// The store reports it forced on and locked on a development site.
		$bindings['development_site']                   = true;
		$bindings['general_settings']['branch_sources'] = array(
			'value'  => true,
			'source' => 'default',
			'locked' => true,
			'error'  => null,
		);
		$xpath = $this->general_view( $bindings );
		self::assertSame( 'Branch sources are always enabled in development.', $help( $xpath, 'ran-booster-branch-sources' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//input[@id="ran-booster-branch-sources" and @checked and @disabled])' ), 'branch_sources is forced on and cannot be changed.' );
		self::assertSame( 'On', trim( (string) $xpath->evaluate( 'string(' . $form( 'branch_sources' ) . '//span[@data-ran-booster-toggle-status])' ) ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(//input[@type="hidden" and @name="ran_booster[preferences][branch_sources]"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//button[@id="ran-booster-save-branch_sources" and @disabled])' ) );

		$bindings['development_site']                   = false;
		$bindings['general_settings']['branch_sources'] = $switch( false, 'code', 'invalid_code' );
		$xpath = $this->general_view( $bindings );
		self::assertSame( 'Set in configuration.', $help( $xpath, 'ran-booster-branch-sources' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//input[@id="ran-booster-branch-sources" and @disabled])' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(//input[@type="hidden" and @name="ran_booster[preferences][branch_sources]"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//button[@id="ran-booster-save-branch_sources" and @disabled])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $form( 'branch_sources' ) . '/div[@data-ran-booster-admin-mutation-error and not(@hidden)]//p[@id="ran-booster-branch-sources-error" and .="Allow branch sources: The configured value is invalid. Correct the named constant; runtime safety restrictions still apply."])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//input[@id="ran-booster-branch-sources" and @aria-invalid="true" and @aria-describedby="ran-booster-branch-sources-help ran-booster-branch-sources-error"])' ) );

		$bindings['general_settings']['branch_sources'] = $switch( false );
		$bindings['general_scope']                      = 'branch_sources';
		$xpath = $this->general_view( $bindings );
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $form( 'branch_sources' ) . ')' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(//*[@id="ran-booster-general-region"] | //*[@id="ran-booster-general-hide_github"])' ), 'A scoped response renders only its own switch.' );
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
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $general . '/details[@open]/summary[not(@aria-label)]/span[@data-ran-booster-ui-disclosure-heading="h3"]/span[@class="ran-booster-troubleshooting__entry-title" and .="General preferences"])' ) );
		self::assertSame( 'Appearance · Core updates · Branch sources · Notifications', trim( (string) $xpath->evaluate( 'string(' . $general . '/details/summary//span[@class="ran-booster-troubleshooting__entry-description"])' ) ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(' . $general . '/details/summary//*[@data-ran-booster-ui-disclosure-meta or @data-ran-booster-badge])' ) );
		$legends = array();
		$count   = (int) $xpath->evaluate( 'count(' . $general . '//fieldset/legend)' );
		for ( $index = 1; $index <= $count; ++$index ) {
			$legends[] = trim( (string) $xpath->evaluate( 'string((' . $general . '//fieldset/legend)[' . $index . '])' ) );
		}
		self::assertSame( 'Appearance · Core updates · Branch sources · Notifications', implode( ' · ', $legends ), 'The summary is built from the group legends.' );
		// Switch badges stay in the body next to their switches.
		self::assertSame( 4.0, $xpath->evaluate( 'count(' . $general . '/details/div[@data-ran-booster-ui-disclosure-content]//span[@data-ran-booster-toggle-status])' ) );

		// History and download limits: open by default, summary from group legends, no badge.
		$limits = '//div[@id="ran-booster-limits-heading"]';
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $limits . '/details[@open]/summary[not(@aria-label)]/span[@data-ran-booster-ui-disclosure-heading="h3"])' ) );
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

	public function test_numeric_limits_form_uses_novalidate_per_field_validity_indicators_and_multi_field_summary(): void {
		$numeric = static fn ( int $value, string $source = 'default', ?string $error = null ): array => array(
			'value'  => $value,
			'source' => $source,
			'locked' => 'code' === $source,
			'error'  => $error,
		);
		$base    = array(
			'general_settings'       => array(
				'hide_github'           => array(
					'value'  => false,
					'source' => 'default',
					'locked' => false,
					'error'  => null,
				),
				'self_update_discovery' => array(
					'value'  => true,
					'source' => 'default',
					'locked' => false,
					'error'  => null,
				),
				'branch_sources'        => array(
					'value'  => false,
					'source' => 'default',
					'locked' => false,
					'error'  => null,
				),
				'history_rows'          => $numeric( 2000 ),
				'history_days'          => $numeric( 30 ),
				'max_download_bytes'    => $numeric( 52428800 ),
			),
			'general_tokens'         => array(
				'numeric' => 'numeric-token',
			),
			'general_scope'          => 'all',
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
		);

		$valid_xpath = $this->general_view( $base );
		self::assertSame( 1.0, $valid_xpath->evaluate( 'count(//form[@data-ran-booster-settings-scope="numeric" and @novalidate and not(contains(@action, "#"))])' ), 'Numeric form uses novalidate and omits a URL fragment so native POST responses honor autofocus.' );
		self::assertSame( 0.0, $valid_xpath->evaluate( 'count(//form[@data-ran-booster-settings-scope!="numeric" and @novalidate])' ) );
		self::assertSame( 1.0, $valid_xpath->evaluate( 'count(//input[@id="ran-booster-history-rows" and @aria-describedby="ran-booster-history-help" and not(@aria-invalid) and not(@autofocus)])' ) );
		self::assertSame( 1.0, $valid_xpath->evaluate( 'count(//input[@id="ran-booster-history-days" and @aria-describedby="ran-booster-history-help" and not(@aria-invalid) and not(@autofocus)])' ) );
		self::assertSame( 1.0, $valid_xpath->evaluate( 'count(//input[@id="ran-booster-max-download-mib" and @aria-describedby="ran-booster-max-download-mib-help" and not(@aria-invalid) and not(@autofocus)])' ) );
		self::assertSame( 3.0, $valid_xpath->evaluate( 'count(//form[@data-ran-booster-settings-scope="numeric"]//p[contains(concat(" ", normalize-space(@class), " "), " ran-wp-ui-validity-indicator ") and @hidden and .//*[local-name()="svg" and @class="ran-wp-ui-validity-indicator__icon"]])' ) );

		// Full-page single invalid field: per-field ValidityIndicator directly under input above help text, autofocus, top notice hidden.
		$single                         = $base;
		$single['general_failed_scope'] = 'numeric';
		$single['general_feedback']     = 'Settings were not saved. Check the fields or reload the page and try again.';
		$single['general_attempted']    = array( 'history_rows' => '50' );
		$single['general_errors']       = array( 'history_rows' => 'Enter a valid value within the displayed limits.' );
		$single_xpath                   = $this->general_view( $single );
		self::assertSame( 1.0, $single_xpath->evaluate( 'count(//input[@id="ran-booster-history-rows" and @value="50" and @aria-invalid="true" and @aria-describedby="ran-booster-history-rows-error ran-booster-history-help" and @autofocus])' ) );
		self::assertSame( 1.0, $single_xpath->evaluate( 'count(//p[@id="ran-booster-history-rows-error" and contains(concat(" ", normalize-space(@class), " "), " ran-wp-ui-validity-indicator ") and not(@hidden) and span="Enter a whole number from 200 to 100,000."])' ) );
		self::assertSame( 1.0, $single_xpath->evaluate( 'count(//div[@class="ran-booster-settings-field"][p/input[@id="ran-booster-history-rows"] and p/following-sibling::p[1][@id="ran-booster-history-rows-error"]]/following::p[@id="ran-booster-history-help"])' ) );
		self::assertSame( 1.0, $single_xpath->evaluate( 'count(//div[@id="ran-booster-general-numeric-error" and @hidden and @data-ran-booster-general-failed and not(@role) and not(@data-ran-booster-save-level-error)])' ) );
		self::assertSame( 0.0, $single_xpath->evaluate( 'count(//input[@id="ran-booster-history-days" and (@aria-invalid or @autofocus)])' ) );

		// HTMX fragment responses omit autofocus so HTMX settling cannot steal focus after Booster's focus guard declines.
		$htmx_single                           = $single;
		$htmx_single['general_scope']          = 'numeric';
		$htmx_single['general_save_succeeded'] = false;
		$htmx_single_xpath                     = $this->general_view( $htmx_single );
		self::assertSame( 1.0, $htmx_single_xpath->evaluate( 'count(//input[@id="ran-booster-history-rows" and @aria-invalid="true" and @aria-describedby="ran-booster-history-rows-error ran-booster-history-help" and not(@autofocus)])' ) );
		self::assertSame( 0.0, $htmx_single_xpath->evaluate( 'count(//*[@autofocus])' ) );

		$_SERVER['HTTP_HX_REQUEST'] = 'true';
		try {
			$htmx_header_xpath = $this->general_view( $single );
			self::assertSame( 0.0, $htmx_header_xpath->evaluate( 'count(//*[@autofocus])' ) );
		} finally {
			unset( $_SERVER['HTTP_HX_REQUEST'] );
		}

		// Full-page multiple invalid fields: per-field indicators + top summary notice linking to each input + autofocus on first invalid only.
		$multi                         = $base;
		$multi['general_failed_scope'] = 'numeric';
		$multi['general_feedback']     = 'Settings were not saved. Check the fields or reload the page and try again.';
		$multi['general_attempted']    = array(
			'history_days'       => 'abc',
			'max_download_bytes' => '600',
		);
		$multi['general_errors']       = array(
			'history_days'       => 'Enter a valid value within the displayed limits.',
			'max_download_bytes' => 'Enter a valid value within the displayed limits.',
		);
		$multi_xpath                   = $this->general_view( $multi );
		self::assertSame( 1.0, $multi_xpath->evaluate( 'count(//input[@id="ran-booster-history-days" and @aria-invalid="true" and @aria-describedby="ran-booster-history-days-error ran-booster-history-help" and @autofocus])' ) );
		self::assertSame( 1.0, $multi_xpath->evaluate( 'count(//input[@id="ran-booster-max-download-mib" and @aria-invalid="true" and @aria-describedby="ran-booster-max-download-mib-error ran-booster-max-download-mib-help" and not(@autofocus)])' ) );
		self::assertSame( 1.0, $multi_xpath->evaluate( 'count(//p[@id="ran-booster-history-days-error" and not(@hidden) and span="Enter a whole number from 1 to 365."])' ) );
		self::assertSame( 1.0, $multi_xpath->evaluate( 'count(//p[@id="ran-booster-max-download-mib-error" and not(@hidden) and span="Enter a number from 1 to under 512 MiB."])' ) );
		self::assertSame( 1.0, $multi_xpath->evaluate( 'count(//p[@id="ran-booster-max-download-mib-error"]/following-sibling::div[contains(@class, "ran-booster-popover-anchor")]/p[@id="ran-booster-max-download-mib-help"])' ) );
		self::assertSame( 1.0, $multi_xpath->evaluate( 'count(//div[@id="ran-booster-general-numeric-error" and not(@hidden) and @role="alert" and @tabindex="-1" and @data-ran-booster-field-summary-only and not(@data-ran-booster-save-level-error)]//ul[@data-ran-booster-field-error-summary and @data-ran-booster-ui-notice-request-field])' ) );
		self::assertSame( 1.0, $multi_xpath->evaluate( 'count(//ul[@data-ran-booster-field-error-summary]/li[@data-field-id="ran-booster-history-days"]/a[@href="#ran-booster-history-days" and .="Retention days: Enter a whole number from 1 to 365."])' ) );
		self::assertSame( 1.0, $multi_xpath->evaluate( 'count(//ul[@data-ran-booster-field-error-summary]/li[@data-field-id="ran-booster-max-download-mib"]/a[@href="#ran-booster-max-download-mib" and .="Maximum repository ZIP download (MiB): Enter a number from 1 to under 512 MiB."])' ) );
		self::assertSame( 1.0, $multi_xpath->evaluate( 'count(//*[@id="ran-booster-history-days-error"])' ), 'Field indicator IDs must never duplicate in the top summary notice.' );
		self::assertSame( 1.0, $multi_xpath->evaluate( 'count(//*[@id="ran-booster-max-download-mib-error"])' ), 'Field indicator IDs must never duplicate in the top summary notice.' );

		// Locked configuration error must not receive autofocus; autofocus moves to the first unlocked invalid field.
		$locked                                     = $multi;
		$locked['general_settings']['history_rows'] = $numeric( 2000, 'code', 'invalid_code' );
		$locked_xpath                               = $this->general_view( $locked );
		self::assertSame( 1.0, $locked_xpath->evaluate( 'count(//input[@id="ran-booster-history-rows" and @disabled and @aria-invalid="true" and not(@autofocus)])' ) );
		self::assertSame( 1.0, $locked_xpath->evaluate( 'count(//input[@id="ran-booster-history-days" and @autofocus])' ) );

		// Save-level error (e.g. stale token) stays visible alongside 1 invalid field and alongside 2 invalid fields.
		$stale_feedback                     = 'Settings changed or GitHub eligibility changed. Review the current values and save again.';
		$stale_with_one                     = $single;
		$stale_with_one['general_feedback'] = $stale_feedback;
		$stale_with_one_xpath               = $this->general_view( $stale_with_one );
		self::assertSame( 1.0, $stale_with_one_xpath->evaluate( 'count(//div[@id="ran-booster-general-numeric-error" and not(@hidden) and @role="alert" and @tabindex="-1" and @data-ran-booster-save-level-error and not(@data-ran-booster-field-summary-only)]//p[@data-ran-booster-ui-notice-primary and .="' . $stale_feedback . '"])' ) );
		self::assertSame( 1.0, $stale_with_one_xpath->evaluate( 'count(//p[@id="ran-booster-history-rows-error" and not(@hidden)])' ) );

		$stale_with_two                     = $multi;
		$stale_with_two['general_feedback'] = $stale_feedback;
		$stale_with_two_xpath               = $this->general_view( $stale_with_two );
		self::assertSame( 1.0, $stale_with_two_xpath->evaluate( 'count(//div[@id="ran-booster-general-numeric-error" and not(@hidden) and @role="alert" and @tabindex="-1" and @data-ran-booster-save-level-error and not(@data-ran-booster-field-summary-only)]//p[@data-ran-booster-ui-notice-primary and .="' . $stale_feedback . '"])' ) );
		self::assertSame( 2.0, $stale_with_two_xpath->evaluate( 'count(//ul[@data-ran-booster-field-error-summary]/li/a)' ) );

		// Write failure with 0 request errors but 1 locked configuration error still shows the save-level notice.
		$write_failure                                     = $base;
		$write_failure['general_failed_scope']             = 'numeric';
		$write_failure['general_feedback']                 = 'Settings were not saved. Check the fields or reload the page and try again.';
		$write_failure['general_settings']['history_rows'] = $numeric( 2000, 'code', 'invalid_code' );
		$write_failure_xpath                               = $this->general_view( $write_failure );
		self::assertSame( 1.0, $write_failure_xpath->evaluate( 'count(//div[@id="ran-booster-general-numeric-error" and not(@hidden) and @role="alert" and @data-ran-booster-save-level-error])' ) );
		self::assertSame( 1.0, $write_failure_xpath->evaluate( 'count(//p[@id="ran-booster-history-rows-error" and not(@hidden)])' ) );

		// Non-field failure (e.g. stale token) keeps the top notice visible with alert role and leaves inputs valid.
		$stale                         = $base;
		$stale['general_scope']        = 'numeric';
		$stale['general_failed_scope'] = 'numeric';
		$stale['general_feedback']     = $stale_feedback;
		$stale_xpath                   = $this->general_view( $stale );
		self::assertSame( 1.0, $stale_xpath->evaluate( 'count(//div[@id="ran-booster-general-numeric-error" and not(@hidden) and @role="alert" and @tabindex="-1" and @data-ran-booster-save-level-error])' ) );
		self::assertSame( 0.0, $stale_xpath->evaluate( 'count(//ul[@data-ran-booster-field-error-summary])' ) );
		self::assertSame( 0.0, $stale_xpath->evaluate( 'count(//form[@data-ran-booster-settings-scope="numeric"]//input[@aria-invalid or @autofocus])' ) );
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

	public function test_deployment_failure_emails_switch_renders_on_by_default_and_saves_via_dispatcher(): void {
		$switch   = static fn ( bool $value, string $source = 'default' ): array => array(
			'value'  => $value,
			'source' => $source,
			'locked' => false,
			'error'  => null,
		);
		$bindings = array(
			'general_settings'   => array(
				'hide_github'               => $switch( false ),
				'self_update_discovery'     => $switch( true ),
				'branch_sources'            => $switch( false ),
				'deployment_failure_emails' => $switch( true ),
				'history_rows'              => array(
					'value'  => 2000,
					'source' => 'default',
					'locked' => false,
					'error'  => null,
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
			'general_tokens'     => array(
				'deployment_failure_emails' => 'email-token',
			),
			'development_site'   => false,
			'site_address'       => 'example.com',
			'paused_counts'      => array(),
			'general_scope'      => 'all',
			'general_token'      => 'token',
			'general_feedback'   => null,
			'general_errors'     => array(),
			'general_attempted'  => array(),
			'github_visibility'  => array(
				'eligible' => true,
				'hidden'   => false,
				'reason'   => 'eligible',
			),
			'core_update_status' => array(),
			'check_available'    => false,
			'native_update_url'  => null,
		);
		$xpath    = $this->general_view( $bindings );
		$form     = '//div[@id="ran-booster-general-deployment_failure_emails"]/form[@data-ran-booster-settings-scope="deployment_failure_emails"]';
		self::assertSame( 1.0, $xpath->evaluate( 'count(//div[@id="ran-booster-general-heading"]' . $form . '/fieldset[@class="ran-booster-settings__group" and legend="Notifications"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $form . '[input[@name="ran_booster[action]" and @value="save-general-settings"] and input[@name="ran_booster[scope]" and @value="deployment_failure_emails"] and input[@name="ran_booster[token]" and @value="email-token"] and fieldset/input[@type="hidden" and @name="ran_booster[preferences][deployment_failure_emails]" and @value="0"]])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $form . '/fieldset/label[@id="ran-booster-deployment-failure-emails-label" and @for="ran-booster-deployment-failure-emails" and .="Deployment failure email notifications"]/following-sibling::div[1]/span[@data-ran-booster-ui-switch="general-preference"]/span[@data-ran-booster-ui-switch-fallback]/input[@id="ran-booster-deployment-failure-emails" and @type="checkbox" and @role="switch" and @name="ran_booster[preferences][deployment_failure_emails]" and @value="1" and @checked and not(@disabled) and @aria-describedby="ran-booster-deployment-failure-emails-help"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $form . '//button[@id="ran-booster-save-deployment_failure_emails" and @type="submit" and @data-ran-booster-toggle-save and not(@disabled)])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $form . '/fieldset/p[@id="ran-booster-deployment-failure-emails-help"]/following-sibling::*[1][self::div and @class="ran-booster-settings__configuration" and @data-ran-booster-ui-disclosure="settings-configuration" and @data-ran-booster-ui-disclosure-density="compact" and @data-ran-booster-configuration-id="ran-booster-configuration-deployment-failure-emails"]/details[@id="ran-booster-configuration-deployment-failure-emails" and summary[@id="ran-booster-configuration-deployment-failure-emails-summary"]]//code[text()="RAN_BOOSTER_DEPLOYMENT_FAILURE_EMAILS"])' ) );
		self::assertSame( 'On', trim( (string) $xpath->evaluate( 'string(' . $form . '//span[@data-ran-booster-toggle-status])' ) ) );

		// Code-locked Off constant disables switch and Save, omits hidden 0 input, and surfaces configuration source.
		$bindings['general_settings']['deployment_failure_emails'] = array(
			'value'  => false,
			'source' => 'code',
			'locked' => true,
			'error'  => null,
		);
		$bindings['general_scope']                                 = 'deployment_failure_emails';
		$locked_xpath = $this->general_view( $bindings );
		self::assertSame( 0.0, $locked_xpath->evaluate( 'count(' . $form . '//input[@type="hidden" and @name="ran_booster[preferences][deployment_failure_emails]"])' ) );
		self::assertSame( 1.0, $locked_xpath->evaluate( 'count(' . $form . '//input[@id="ran-booster-deployment-failure-emails" and @disabled and not(@checked) and not(@aria-invalid) and @aria-describedby="ran-booster-deployment-failure-emails-help"])' ) );
		self::assertSame( 1.0, $locked_xpath->evaluate( 'count(' . $form . '//button[@id="ran-booster-save-deployment_failure_emails" and @disabled])' ) );
		self::assertSame( 'Off', trim( (string) $locked_xpath->evaluate( 'string(' . $form . '//span[@data-ran-booster-toggle-status])' ) ) );
		self::assertStringContainsString( 'Set in configuration', (string) $locked_xpath->evaluate( 'string(' . $form . '//details//p)' ) );
		self::assertSame( 1.0, $locked_xpath->evaluate( 'count(' . $form . '/div[@id="ran-booster-general-deployment_failure_emails-error" and @hidden])' ) );

		// Invalid code constant locks switch, sets aria-invalid/aria-describedby, and renders the scope error notice.
		$bindings['general_settings']['deployment_failure_emails'] = array(
			'value'  => true,
			'source' => 'code',
			'locked' => true,
			'error'  => 'invalid_code',
		);
		$invalid_xpath = $this->general_view( $bindings );
		self::assertSame( 1.0, $invalid_xpath->evaluate( 'count(' . $form . '//input[@id="ran-booster-deployment-failure-emails" and @disabled and @checked and @aria-invalid="true" and @aria-describedby="ran-booster-deployment-failure-emails-help ran-booster-deployment-failure-emails-error"])' ) );
		self::assertSame( 1.0, $invalid_xpath->evaluate( 'count(' . $form . '//button[@id="ran-booster-save-deployment_failure_emails" and @disabled])' ) );
		self::assertSame( 1.0, $invalid_xpath->evaluate( 'count(' . $form . '/div[@id="ran-booster-general-deployment_failure_emails-error" and not(@hidden) and not(@role)]/div[@data-ran-booster-ui-notice-content]/p[@id="ran-booster-deployment-failure-emails-error" and @data-ran-booster-ui-notice-field and contains(., "The configured value is invalid.")])' ) );

		// Dispatcher accepts the deployment_failure_emails scope with manage_options + nonce verification.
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

	public function test_general_preferences_and_limits_share_one_heading_style_and_inline_alignment(): void {
		$css = (string) file_get_contents( dirname( __DIR__, 2 ) . '/assets/ran-booster/65-package-settings.css' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Contract read of repository stylesheet.

		// Both Settings cards keep the ruled legend and 16px heading padding on their first group, dropping only its top margin.
		if ( 1 !== preg_match( '/\n\t\.ran-booster-settings__group:first-of-type \{([^}]*)\}/', $css, $first_group ) ) {
			self::fail( 'The first settings group rule is missing.' );
		}
		self::assertStringContainsString( 'margin-block-start: 0;', $first_group[1] );
		self::assertStringNotContainsString( 'border-block-start', $first_group[1] );
		self::assertStringNotContainsString( 'padding-block-start', $first_group[1] );

		// History and Download limits drop their leading paragraph top margin so every group uses the same 16px legend gap.
		self::assertMatchesRegularExpression( '/\.ran-booster-admin \.ran-booster-settings__history-fields p,\s*\.ran-booster-admin \.ran-booster-settings__group > legend \+ p \{\s*margin-block-start: 0;\s*\}/', $css );

		// Notices, update summaries and Configuration constants share the same flush inline-start edge as labels across both cards.
		self::assertStringNotContainsString( '--ran-booster-switch-gutter', $css );
		self::assertStringNotContainsString( '--ran-booster-switch-content-edge', $css );
		self::assertMatchesRegularExpression( '/\.ran-booster-admin\s*\.ran-booster-settings__group\s*> \.ran-booster-settings__reason \{\s*margin-inline: 0;\s*\}/', $css );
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
