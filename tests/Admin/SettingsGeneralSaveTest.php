<?php
/**
 * General Settings native redirect, save logging, pause-clear warning, storage cache, and paused-count tests.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\Attributes\{PreserveGlobalState, RunInSeparateProcess};
use PHPUnit\Framework\TestCase;
use RAN\{Booster, Dashboard, Plugin};
use RAN\Admin\GitHubVisibility;
use RAN\Deployment\{DeploymentPolicy, PackageSourceGate};
use RAN\Logging\{BoosterLogger, TemporaryDebugCapture};
use RAN\Secrets\{SecretsFile, SecretsStorageProvisioner, SecretsStorageProvisioningResult};
use RAN\Settings\GeneralPreferenceStore;
use RAN\Storage\{Database, PluginRepository};
use ReflectionProperty;

require_once dirname( __DIR__ ) . '/Support/PackageSourceGateWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Settings/GeneralPreferenceStoreWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

final class SettingsGeneralSaveTest extends TestCase {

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
			$GLOBALS['ran_booster_test_environment_type'],
			$GLOBALS['ran_booster_package_view_multisite'],
			$GLOBALS['ran_booster_test_home_url']
		);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_native_redirect_single_and_multisite_and_save_logging_and_pause_clear_warning(): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		$_POST['ran_booster'] = array(
			'action'      => 'save-general-settings',
			'token'       => 'tok',
			'preferences' => array(),
		);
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
			self::assertFalse(
				$dashboard->post_save_general_settings(
					array(
						'scope'       => 'branch_sources',
						'token'       => 'tok',
						'preferences' => array( 'branch_sources' => '1' ),
					)
				)
			);
			self::assertFalse(
				$dashboard->post_save_general_settings(
					array(
						'scope'       => 'hide_github',
						'token'       => 'tok',
						'preferences' => array( 'hide_github' => '0' ),
					)
				)
			);
			foreach ( array( 'prerelease_sources', 'downgrades', 'marker-unknown-scope' ) as $invalid_scope ) {
				self::assertFalse(
					$dashboard->post_save_general_settings(
						array(
							'scope'       => $invalid_scope,
							'token'       => 'tok',
							'preferences' => array(),
						)
					)
				);
			}

			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Controlled option fixture.
			$GLOBALS['ran_booster_general_preference_raw'] = serialize(
				array(
					'branch_sources'         => true,
					'branch_sources_address' => 'example.com',
				)
			);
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
			self::assertFalse(
				$cas_dash->post_save_general_settings(
					array(
						'scope'       => 'branch_sources',
						'token'       => $cas_store->view_snapshot()['tokens']['branch_sources'],
						'preferences' => array( 'branch_sources' => '0' ),
					)
				)
			);
			self::assertFalse( PackageSourceGate::allows( 'branch_sources' ) );
			$partial_state = ( new ReflectionProperty( Dashboard::class, 'general_state' ) )->getValue( $cas_dash );
			self::assertTrue( is_array( $partial_state ) && true === ( $partial_state['feedback_warning'] ?? null ) );

			$entries = array_column( $capture->snapshot()['entries'], 'line' );
			self::assertSame(
				array_merge(
					array(
						'[ran-booster] General Settings save finished. {"operation":"save_branch_sources","outcome_code":"failed","state":"paused"}',
						'[ran-booster] General Settings save finished. {"operation":"save_hide_github","outcome_code":"failed"}',
					),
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
		self::assertSame(
			array(
				'key'     => 'storage_adopt_failed',
				'message' => 'wp-config.php could not be updated.',
			),
			$dashboard->get_settings()['data']['secrets_storage_error']
		);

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
			self::assertSame(
				array(
					'branch_sources' => array(
						'plugin' => 1,
						'theme'  => 0,
					),
				),
				$this->dash( null, $plugins )->get_settings()['data']['paused_counts']
			);
			$GLOBALS['ran_booster_test_environment_type'] = 'local';
			$no_read                                      = $this->createMock( PluginRepository::class );
			$no_read->expects( self::never() )->method( 'all_booster_plugins' );
			self::assertSame( 0, $this->dash( null, $no_read )->get_settings()['data']['paused_counts']['branch_sources']['plugin'] );
		} finally {
			unset( $GLOBALS['ran_booster_general_preference_raw'], $GLOBALS['ran_booster_general_preference_cached_option'] );
		}
	}

	public function test_mutable_release_risk_anchor_and_settings_card_prominent_disclosure_and_escaping(): void {
		$xpath = SettingsPageTest::general_view_xpath(
			array(
				'general_settings' => array(
					'mutable_release_auto_updates' => array(
						'value'  => false,
						'source' => 'default',
						'locked' => false,
						'error'  => null,
					),
				),
				'general_tokens'   => array( 'mutable_release_auto_updates' => 'tok' ),
				'general_scope'    => 'mutable_release_auto_updates',
			)
		);
		self::assertStringContainsString( 'admin.php?page=ran-booster&tab=documentation#ran-booster-automatic-release-updates', (string) $xpath->evaluate( 'string(//p[@id="ran-booster-mutable-release-auto-updates-description"]/a/@href)' ) );

		$tabs = array();
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/documentation.php';
		$docs_xpath = SettingsPageTest::xpath_of( (string) ob_get_clean() );
		unset( $tabs );
		self::assertSame( 1.0, $docs_xpath->evaluate( 'count(//*[@id="ran-booster-automatic-release-updates"])' ) );

		$card_id          = 'ran-card" onclick="alert(1)';
		$card_modifier    = '';
		$card_title       = esc_html( 'Card title' );
		$card_description = esc_html( 'Card summary' );
		$card_badge       = '<span>Badge</span>';
		$card_open        = true;
		$card_body        = '<p>Body</p>';
		$card_attributes  = array( 'data-test' => 'val"><script>alert(1)</script>' );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/settings-card.php';
		$card_xpath = SettingsPageTest::xpath_of( (string) ob_get_clean() );
		unset( $card_id, $card_modifier, $card_title, $card_description, $card_badge, $card_open, $card_body, $card_attributes );
		self::assertSame( 0.0, $card_xpath->evaluate( 'count(//script)' ) );
		self::assertSame( 1.0, $card_xpath->evaluate( 'count(//div[@data-ran-booster-ui-disclosure-density="prominent"]/details[@data-ran-booster-ui-disclosure-fallback and @open][summary//*[@data-ran-booster-ui-disclosure-heading] and summary//*[@data-ran-booster-ui-disclosure-meta]]/div[@data-ran-booster-ui-disclosure-content])' ) );
	}

	/** @param list<Plugin>|PluginRepository $plugins */
	private function dash( ?SecretsStorageProvisioner $storage = null, array|PluginRepository $plugins = array() ): Dashboard {
		if ( null === $storage ) {
			$storage = $this->createStub( SecretsStorageProvisioner::class );
			$storage->method( 'status' )->willReturn( SecretsStorageProvisioningResult::unsupported( 'unused', 'Unused.' ) );
			$storage->method( 'recovery_state' )->willReturn( null );
		}
		return SettingsPageTest::make_dashboard( $this->createStub( SecretsFile::class ), $this->createStub( Database::class ), $this->createStub( Booster::class ), $storage, $plugins );
	}

	private function capture_response( Dashboard $dashboard ): string {
		try {
			SettingsPageTest::make_dispatcher( $dashboard, $this->createStub( PluginRepository::class ), $this->createStub( \RAN\Storage\ThemeRepository::class ), $this->createStub( \RAN\WordPress\WordPressUpdaterLock::class ), true )->dispatch_post_requests();
			self::fail( 'Expected terminating response.' );
		} catch ( \DomainException $response ) {
			return $response->getMessage();
		}
	}
}
