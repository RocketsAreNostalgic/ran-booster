<?php
/**
 * View rendering, HTMX OOB notice capability gating, escaping, fail-closed query, and constant-override tests for General Settings.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use Closure;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\Admin\GitHubVisibility;
use RAN\Booster;
use RAN\Dashboard;
use RAN\Secrets\SecretsFile;
use RAN\Secrets\SecretsStorageProvisioner;
use RAN\Secrets\SecretsStorageProvisioningResult;
use RAN\Settings\GeneralPreferenceStore;
use RAN\Storage\Database;
use ReflectionProperty;

require_once dirname( __DIR__ ) . '/Support/PackageSourceGateWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Settings/GeneralPreferenceStoreWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

/** Escaping, capability, fail-closed query, transaction-error, and constant-override contracts for General Settings. */
final class SettingsGeneralViewTest extends TestCase {

	#[After]
	protected function reset_general_view_globals(): void {
		$_GET = array();
		unset( $_SERVER['HTTP_HX_REQUEST'], $_SERVER['QUERY_STRING'], $_SERVER['REQUEST_URI'], $GLOBALS['ran_booster_test_capabilities'], $GLOBALS['ran_booster_notice_scope_screen'], $GLOBALS['ran_booster_test_plugin_page_hookname'], $GLOBALS['ran_booster_test_environment_type'], $GLOBALS['ran_booster_test_home_url'] );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_scoped_htmx_regions_oob_core_dev_notice_and_translated_hook_prefix(): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		$GLOBALS['ran_booster_notice_scope_screen'] = null;
		$GLOBALS['ran_booster_test_capabilities']   = array( 'manage_options' => true );
		$enabled_doc                                = self::serialize_doc( array( 'self_update_discovery' => true ) );
		$this->set_wpdb( static fn (): string => self::serialize_doc( array( 'self_update_discovery' => false ) ) );
		$dashboard = $this->settings_dashboard();
		( new ReflectionProperty( Dashboard::class, 'admin_tabs' ) )->setValue( $dashboard, null );

		$off = $dashboard->render_general_settings_region( true );
		self::assertSame( 1, substr_count( $off, 'id="ran-booster-core-development-notice-slot" hx-swap-oob="true"' ) );
		self::assertSame( 1, substr_count( $off, 'data-ran-booster-core-development-notice' ), 'Dormant saved false must not suppress the source-checkout development notice.' );
		$off_xpath = SettingsPageTest::xpath_of( $off );
		self::assertSame( 1.0, $off_xpath->evaluate( 'count(//input[@id="ran-booster-self-update-discovery" and @disabled and not(@checked)])' ) );
		self::assertSame( 0.0, $off_xpath->evaluate( 'count(//input[@type="hidden" and @name="ran_booster[preferences][self_update_discovery]"])' ) );
		self::assertSame( 1.0, $off_xpath->evaluate( 'count(//button[@id="ran-booster-save-self_update_discovery" and @disabled])' ) );

		foreach ( array(
			'self_update_discovery' => array( 'id="ran-booster-general-self_update_discovery"', 'id="ran-booster-history-rows"', 'hx-sync="closest form:queue last"' ),
			'numeric'               => array( 'id="ran-booster-general-numeric"', 'hx-swap-oob', 'hx-sync="this:drop"' ),
			'hide_github'           => array( 'hx-target="#ran-booster-general-hide_github"', 'id="ran-booster-general-numeric"', 'hx-sync="closest form:queue last"' ),
		) as $scope => list( $must_have, $must_not_have, $expected_sync ) ) {
			$fragment = $dashboard->render_general_settings_region( true, $scope );
			self::assertStringContainsString( $must_have, $fragment, $scope );
			self::assertStringContainsString( $expected_sync, $fragment, $scope );
			self::assertStringNotContainsString( $must_not_have, $fragment, $scope );
		}

		$this->set_wpdb( static fn (): string => $enabled_doc );
		self::assertSame( 1, substr_count( $dashboard->render_general_settings_region( true ), 'data-ran-booster-core-development-notice' ) );
		$reads = 0;
		$this->set_wpdb(
			static function () use ( &$reads, $enabled_doc ): array {
				return array( $enabled_doc, ++$reads >= 2 ? 'controlled' : '' );
			}
		);
		$unknown = $dashboard->render_general_settings_region( true );
		self::assertStringNotContainsString( 'hx-swap-oob', $unknown );
		self::assertStringContainsString( 'data-ran-booster-general-saved', $unknown );

		$this->set_wpdb( static fn (): string => $enabled_doc );
		$GLOBALS['ran_booster_test_plugin_page_hookname'] = static fn ( string $slug, string $parent_page ): string => 'ran-booster' === $parent_page ? 'propulseur_page_' . $slug : 'admin_page_' . $slug;
		self::assertSame( 1, substr_count( $dashboard->render_general_settings_region( true, 'self_update_discovery' ), 'data-ran-booster-core-development-notice' ) );

		$GLOBALS['ran_booster_test_capabilities'] = array_fill_keys( array( 'manage_options', 'manage_network_plugins' ), false );
		self::assertStringNotContainsString( 'data-ran-booster-core-development-notice', $dashboard->render_general_settings_region( false ) );

		$dev_branch = SettingsPageTest::xpath_of( $dashboard->render_general_settings_region( true, 'branch_sources' ) );
		self::assertSame( 1.0, $dev_branch->evaluate( 'count(//input[@id="ran-booster-branch-sources" and @checked and @disabled])' ) );
		self::assertSame( 0.0, $dev_branch->evaluate( 'count(//input[@type="hidden" and @name="ran_booster[preferences][branch_sources]"])' ) );

		$GLOBALS['ran_booster_test_environment_type'] = 'production';
		$GLOBALS['ran_booster_test_home_url']         = 'https://www.Example.COM:8443/wp/';
		$this->set_wpdb( static fn (): string => self::serialize_doc( array_combine( array( 'self_update_discovery', 'branch_sources', 'branch_sources_address' ), array( true, true, 'example.com:8443/wp' ) ) ) );
		self::assertStringContainsString( 'example.com:8443/wp', $dashboard->render_general_settings_region( true, 'branch_sources' ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_native_general_saved_query_fails_closed_and_malformed_document_suppresses_it(): void {
		$this->set_wpdb();
		$dashboard    = $this->settings_dashboard();
		$result_xpath = '//*[@data-ran-booster-feedback]/*[@data-feedback-key="general_saved" and @data-intent="success" and @role="status"]';

		$initial_count = SettingsPageTest::general_view_xpath( $dashboard->get_settings()['data'] )->evaluate( 'count(' . $result_xpath . ')' );
		self::assertSame( 0.0, $initial_count );
		$_GET['general_saved'] = '1';
		unset( $_SERVER['QUERY_STRING'], $_SERVER['REQUEST_URI'] );
		self::assertSame( 0.0, SettingsPageTest::general_view_xpath( $dashboard->get_settings()['data'] )->evaluate( 'count(' . $result_xpath . ')' ) );

		foreach ( array(
			'REQUEST_URI'  => array( array( '/wp-admin/admin.php?page=ran-booster-settings&general.saved=1', '/wp-admin/admin.php#tab?general_saved=1' ), '/wp-admin/admin.php?page=ran-booster-settings&general_saved=1#tab' ),
			'QUERY_STRING' => array( array( 'page=ran-booster-settings&general.saved=1', 'page=ran-booster-settings&general+saved=1', 'page=ran-booster-settings&general%20saved=1', 'page=ran-booster-settings&general_saved=0&general.saved=1' ), 'page=ran-booster-settings&general_saved=1' ),
		) as $server_key => list( $bad_values, $good_value ) ) {
			unset( $_SERVER['REQUEST_URI'], $_SERVER['QUERY_STRING'] );
			foreach ( $bad_values as $bad ) {
				$_SERVER[ $server_key ] = $bad;
				self::assertSame( 0.0, SettingsPageTest::general_view_xpath( $dashboard->get_settings()['data'] )->evaluate( 'count(' . $result_xpath . ')' ), $bad );
			}
			$_SERVER[ $server_key ] = $good_value;
			self::assertSame( 1.0, SettingsPageTest::general_view_xpath( $dashboard->get_settings()['data'] )->evaluate( 'count(' . $result_xpath . ')' ), $good_value );
		}

		$this->set_wpdb( static fn (): string => 'malformed' );
		$malformed = SettingsPageTest::general_view_xpath( $dashboard->get_settings()['data'] );
		self::assertSame( 0.0, $malformed->evaluate( 'count(//*[@data-feedback-key="general_saved"])' ) );
		self::assertSame( 1.0, $malformed->evaluate( 'count(//*[@id="ran-booster-general-error" and not(@data-feedback-key)])' ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_locked_switches_numeric_validation_db_transaction_error_and_escaping(): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		$field    = static fn ( bool|int $value, string $source = 'default', bool $locked = false, ?string $error = null ): array => array_combine( array( 'value', 'source', 'locked', 'error' ), array( $value, $source, $locked, $error ) );
		$bindings = array_combine(
			array( 'general_settings', 'general_tokens', 'general_feedback', 'general_errors', 'general_attempted', 'general_failed_scope', 'core_update_check_error', 'check_available', 'site_address' ),
			array( array_combine( array( 'hide_github', 'self_update_discovery', 'branch_sources', 'deployment_failure_emails', 'history_rows', 'history_days', 'max_download_bytes' ), array( $field( true, 'saved', false ), $field( false, 'code', true ), $field( false, 'code', true, 'invalid_code' ), $field( false, 'code', true ), $field( 2000, 'code', true, 'invalid_code' ), $field( 30 ), $field( 52428800 ) ) ), array( 'numeric' => 'tok"><script>alert(1)</script>' ), 'Failure <script>alert("fb")</script>', array( 'history_days' => 'Invalid' ), array( 'history_days' => '"><script>alert("att")</script>' ), 'numeric', 'Check failed <script>alert("chk")</script>', true, 'example.com/<script>alert("site")</script>' )
		);
		$xpath    = SettingsPageTest::general_view_xpath( $bindings );
		self::assertSame( 0.0, $xpath->evaluate( 'count(//script)' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//input[@type="hidden" and @name="ran_booster[preferences][hide_github]" and @value="0"])' ) );
		foreach ( array( 'self_update_discovery', 'branch_sources', 'deployment_failure_emails' ) as $locked ) {
			self::assertSame( 0.0, $xpath->evaluate( 'count(//input[@type="hidden" and @name="ran_booster[preferences][' . $locked . ']"])' ), $locked );
		}
		self::assertSame( 1.0, $xpath->evaluate( 'count(//input[@id="ran-booster-history-rows" and @disabled and @aria-invalid="true" and not(@autofocus)])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//input[@id="ran-booster-history-days" and @aria-invalid="true" and @autofocus])' ) );

		$_SERVER['HTTP_HX_REQUEST'] = 'true';
		self::assertSame( 0.0, SettingsPageTest::general_view_xpath( $bindings )->evaluate( 'count(//*[@autofocus])' ) );
		unset( $_SERVER['HTTP_HX_REQUEST'] );

		$GLOBALS['ran_booster_general_preference_raw'] = 'a:0:{}';
		$wpdb           = $this->set_wpdb();
		$store          = new GeneralPreferenceStore();
		$token          = $store->view_snapshot()['tokens']['numeric'];
		$submit_numeric = function ( array $prefs ) use ( $store, $token, &$wpdb ): array {
			$dash = $this->settings_dashboard();
			( new ReflectionProperty( Dashboard::class, 'github_visibility' ) )->setValue( $dash, new GitHubVisibility( $store, null, $wpdb ) );
			self::assertFalse( $dash->post_save_general_settings( array_combine( array( 'scope', 'token', 'preferences' ), array( 'numeric', $token, $prefs ) ) ) );
			$data = $dash->get_settings()['data'];
			return array( $data, SettingsPageTest::general_view_xpath( $data ) );
		};

		$bad_prefs                      = array_combine( array( 'history_rows', 'history_days', 'max_download_mib' ), array( '', '30', '999' ) );
		list( $nojs_data, $nojs_xpath ) = $submit_numeric( $bad_prefs );
		self::assertFalse( $nojs_data['general_save_level_error'] );
		self::assertSame( 1.0, $nojs_xpath->evaluate( 'count(//div[@id="ran-booster-general-numeric-error" and not(@hidden) and @role="alert" and @data-ran-booster-field-summary-only and not(@data-ran-booster-save-level-error)])' ) );
		self::assertSame( 2.0, $nojs_xpath->evaluate( 'count(//ul[@data-ran-booster-field-error-summary]/li/a)' ) );

		$wpdb = $this->set_wpdb( null, static fn ( string $sql ): bool => 'START TRANSACTION' !== $sql );
		foreach ( array(
			array( array_combine( array( 'history_rows', 'history_days', 'max_download_mib' ), array( '50', '30', '50' ) ), 0.0 ),
			array( $bad_prefs, 2.0 ),
		) as list( $prefs, $summary_links ) ) {
			list( $tx_data, $tx_xpath ) = $submit_numeric( $prefs );
			self::assertTrue( $tx_data['general_save_level_error'] );
			self::assertSame( 1.0, $tx_xpath->evaluate( 'count(//div[@id="ran-booster-general-numeric-error" and not(@hidden) and @role="alert" and @data-ran-booster-save-level-error and not(@data-ran-booster-field-summary-only)])' ) );
			self::assertSame( $summary_links, $tx_xpath->evaluate( 'count(//ul[@data-ran-booster-field-error-summary]/li/a)' ) );
			self::assertSame( $prefs['history_rows'], (string) $tx_xpath->evaluate( 'string(//input[@id="ran-booster-history-rows"]/@value)' ) );
			self::assertSame( $prefs['max_download_mib'], (string) $tx_xpath->evaluate( 'string(//input[@id="ran-booster-max-download-mib"]/@value)' ) );
		}
	}

	/** @return array<string, array{mixed, bool, string, bool, bool, list<string>, list<string>}> */
	public static function download_limit_display_cases(): array {
		return array(
			'unset default'    => array( null, false, '50', false, false, array( '52428800' ), array( 'Invalid; archive downloads blocked' ) ),
			'valid constant'   => array( 20 * 1024 * 1024, true, '20', true, false, array( '20971520' ), array( 'Invalid; archive downloads blocked' ) ),
			'invalid constant' => array( false, true, '', true, true, array( 'Invalid; archive downloads blocked' ), array( '52428800' ) ),
		);
	}

	/**
	 * @param list<string> $contains
	 * @param list<string> $excludes
	 */
	#[DataProvider( 'download_limit_display_cases' )]
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_download_limit_constant_projection_renders_active_or_blocked_state( mixed $constant, bool $define_constant, string $expected_value, bool $disabled, bool $invalid, array $contains, array $excludes ): void {
		if ( $define_constant ) {
			define( 'RAN_BOOSTER_MAX_DOWNLOAD_BYTES', $constant );
		}
		$xpath = SettingsPageTest::general_view_xpath( array_combine( array( 'general_settings', 'general_tokens', 'general_scope', 'general_save_succeeded', 'general_feedback', 'general_failed_scope', 'general_save_level_error' ), array( ( new GeneralPreferenceStore() )->projection(), array( 'numeric' => 'token' ), 'numeric', $invalid ? false : null, $invalid ? 'Settings could not be saved.' : null, $invalid ? 'numeric' : null, $invalid ) ) );
		$html  = (string) $xpath->document->saveHTML();
		self::assertSame( $expected_value, (string) $xpath->evaluate( 'string(//input[@id="ran-booster-max-download-mib"]/@value)' ) );
		self::assertSame( $disabled ? 1.0 : 0.0, $xpath->evaluate( 'count(//input[@id="ran-booster-max-download-mib" and @disabled])' ) );
		self::assertSame( $invalid ? 1.0 : 0.0, $xpath->evaluate( 'count(//input[@id="ran-booster-max-download-mib" and @aria-invalid="true"])' ) );
		foreach ( $contains as $expected ) {
			self::assertStringContainsString( $expected, $html );
		}
		foreach ( $excludes as $forbidden ) {
			self::assertStringNotContainsString( $forbidden, $html );
		}
	}

	public function test_activity_log_and_git_zip_download_limits_copy_popover_and_accessibility_wiring(): void {
		$field = static fn ( bool|int $value ): array => array(
			'value'  => $value,
			'source' => 'default',
			'locked' => false,
			'error'  => null,
		);
		$xpath = SettingsPageTest::general_view_xpath(
			array(
				'general_settings' => array(
					'history_rows'       => $field( 2000 ),
					'history_days'       => $field( 30 ),
					'max_download_bytes' => $field( 52428800 ),
				),
				'general_tokens'   => array( 'numeric' => 'tok' ),
			)
		);
		$html  = (string) $xpath->document->saveHTML();

		self::assertSame(
			'Activity log and Git ZIP file download limits',
			trim( (string) $xpath->evaluate( 'string(//*[@id="ran-booster-limits-heading"]//*[contains(@class,"ran-booster-disclosure-card__title")])' ) )
		);
		self::assertSame(
			'Activity log retention · Git ZIP file download limits',
			trim( (string) $xpath->evaluate( 'string(//*[@id="ran-booster-limits-heading"]//*[contains(@class,"ran-booster-disclosure-card__description")])' ) )
		);
		self::assertSame( 'Activity log retention', trim( (string) $xpath->evaluate( 'string(//div[@id="ran-booster-general-numeric"]//fieldset[1]/legend)' ) ) );
		self::assertSame( 'Git ZIP file download limits', trim( (string) $xpath->evaluate( 'string(//div[@id="ran-booster-general-numeric"]//fieldset[2]/legend)' ) ) );
		self::assertSame( 'Maximum Git ZIP file download (MiB)', trim( (string) $xpath->evaluate( 'string(//label[@for="ran-booster-max-download-mib"])' ) ) );
		self::assertSame( 'Maximum Git ZIP file download (MiB)', (string) $xpath->evaluate( 'string(//input[@id="ran-booster-max-download-mib"]/@data-field-label)' ) );
		self::assertSame( 'ran-booster-history-help', (string) $xpath->evaluate( 'string(//input[@id="ran-booster-history-rows"]/@aria-describedby)' ) );
		self::assertSame( 'ran-booster-history-help', (string) $xpath->evaluate( 'string(//input[@id="ran-booster-history-days"]/@aria-describedby)' ) );
		self::assertSame( 'ran-booster-max-download-mib-help', (string) $xpath->evaluate( 'string(//input[@id="ran-booster-max-download-mib"]/@aria-describedby)' ) );
		foreach ( array( 'ran-booster-history-help', 'ran-booster-max-download-mib-help' ) as $described_id ) {
			self::assertSame( 1.0, $xpath->evaluate( 'count(//*[@id="' . $described_id . '"])' ), $described_id );
		}
		self::assertSame(
			'Applies to Booster’s Activity log only — not plugin or theme backups, checkpoints, or retained ZIP archives. Lowering these values does not immediately delete protected records. Pruned records cannot be recovered.',
			trim( (string) $xpath->evaluate( 'string(//*[@id="ran-booster-history-help"])' ) )
		);
		self::assertSame(
			'Limits the maximum compressed Git ZIP archive size downloaded for package installs and updates.',
			trim( (string) $xpath->evaluate( 'string(//*[@id="ran-booster-max-download-mib-help"])' ) )
		);
		self::assertSame( 1.0, $xpath->evaluate( 'count(//div[@id="ran-booster-general-numeric"]//details[@data-ran-booster-popover and not(@id)])' ) );
		self::assertSame( 'About Git ZIP expanded-content limits', trim( (string) $xpath->evaluate( 'string(//div[@id="ran-booster-general-numeric"]//details[@data-ran-booster-popover]/summary)' ) ) );
		self::assertSame(
			'Both Published releases and Branch packages enforce a shared expanded-content ceiling of 200 MiB (209,715,200 bytes; 4× this compressed download limit).',
			trim( (string) $xpath->evaluate( 'string(//div[@id="ran-booster-general-numeric"]//details[@data-ran-booster-popover]//*[@data-ran-booster-popover-content])' ) )
		);
		self::assertStringNotContainsString( 'About branch package limits', $html );
		self::assertStringNotContainsString( 'separate expanded-content ceiling', $html );

		// Overflow boundary mirrors 32-bit host fallback copy without rendering a popover.
		$overflow_xpath = SettingsPageTest::general_view_xpath(
			array(
				'general_settings' => array(
					'history_rows'       => $field( 2000 ),
					'history_days'       => $field( 30 ),
					'max_download_bytes' => $field( intdiv( PHP_INT_MAX, 4 ) + 1 ),
				),
				'general_tokens'   => array( 'numeric' => 'tok' ),
				'general_scope'    => 'numeric',
			)
		);
		self::assertSame( 0.0, $overflow_xpath->evaluate( 'count(//details[@data-ran-booster-popover])' ) );
		self::assertSame(
			'The derived 4× expanded-content ceiling for Published releases and Branch packages cannot be calculated on this host.',
			trim( (string) $overflow_xpath->evaluate( 'string(//div[@id="ran-booster-general-numeric"]//fieldset[2]/p[@class="description"])' ) )
		);
	}

	/** @return array<string, array{array{value:bool,source:string,locked:bool,error:?string}, array{effective_mode:string,reason:string}, bool, bool, string, string, string}> */
	public static function booster_core_updates_view_cases(): array {
		$field  = static fn ( bool $value, string $source, bool $locked, ?string $error = null ): array => array(
			'value'  => $value,
			'source' => $source,
			'locked' => $locked,
			'error'  => $error,
		);
		$status = static fn ( string $effective_mode, string $reason ): array => array(
			'effective_mode' => $effective_mode,
			'reason'         => $reason,
		);
		return array(
			'source checkout default true'      => array( $field( true, 'default', false ), $status( 'disabled', 'source_checkout' ), true, false, '0', 'Inactive', 'This development copy cannot receive Booster core updates.' ),
			'source checkout dormant false'     => array( $field( false, 'saved', false ), $status( 'disabled', 'source_checkout' ), true, false, '0', 'Inactive', 'This development copy cannot receive Booster core updates.' ),
			'source checkout constant auto'     => array( $field( true, 'code', true ), $status( 'disabled', 'source_checkout' ), true, false, '0', 'Inactive', 'This development copy cannot receive Booster core updates.' ),
			'missing or invalid release marker' => array( $field( true, 'default', false ), $status( 'disabled', 'release_marker_missing_or_invalid' ), true, false, '0', 'Inactive', 'This installation cannot verify its release information.' ),
			'constant enabled override'         => array( $field( true, 'code', true ), $status( 'enabled', 'configuration_enabled' ), true, true, '1', 'Active', 'Booster core updates are enabled.' ),
			'constant disabled override'        => array( $field( false, 'code', true ), $status( 'disabled', 'configuration_disabled' ), true, false, '0', 'Inactive', 'Your site configuration has turned Booster core updates off.' ),
			'verified release enabled'          => array( $field( true, 'default', false ), $status( 'enabled', 'verified_release' ), false, true, '1', 'Active', 'Booster core updates are enabled.' ),
			'verified release preference off'   => array( $field( false, 'saved', false ), $status( 'disabled', 'preference_disabled' ), false, false, '0', 'Inactive', 'Booster core updates are turned off. Enable the switch to turn them on.' ),
		);
	}

	/**
	 * @param array{value:bool,source:string,locked:bool,error:?string} $discovery_field
	 * @param array{effective_mode:string,reason:string}                $core_update_status
	 */
	#[DataProvider( 'booster_core_updates_view_cases' )]
	public function test_booster_core_updates_group_locks_provenance_and_renders_accessible_labels(
		array $discovery_field,
		array $core_update_status,
		bool $expected_locked,
		bool $expected_checked,
		string $expected_confirmed,
		string $expected_badge,
		string $expected_reason_fragment
	): void {
		$xpath = SettingsPageTest::general_view_xpath(
			array(
				'general_settings'   => array( 'self_update_discovery' => $discovery_field ),
				'general_tokens'     => array( 'self_update_discovery' => 'tok' ),
				'general_scope'      => 'self_update_discovery',
				'core_update_status' => $core_update_status,
			)
		);

		self::assertSame( 'Booster core updates', trim( (string) $xpath->evaluate( 'string(//fieldset/legend)' ) ) );
		self::assertSame( 'Check for Booster core updates', trim( (string) $xpath->evaluate( 'string(//label[@id="ran-booster-self-update-discovery-label"])' ) ) );
		self::assertSame( $expected_confirmed, (string) $xpath->evaluate( 'string(//form[@data-ran-booster-settings-scope="self_update_discovery"]/@data-ran-booster-confirmed)' ) );
		self::assertSame( $expected_badge, trim( (string) $xpath->evaluate( 'string(//*[@data-ran-booster-toggle-status])' ) ) );
		self::assertSame( $expected_locked ? 1.0 : 0.0, $xpath->evaluate( 'count(//input[@id="ran-booster-self-update-discovery" and @role="switch" and @disabled])' ) );
		self::assertSame( $expected_checked ? 1.0 : 0.0, $xpath->evaluate( 'count(//input[@id="ran-booster-self-update-discovery" and @checked])' ) );
		self::assertSame( $expected_locked ? 0.0 : 1.0, $xpath->evaluate( 'count(//input[@type="hidden" and @name="ran_booster[preferences][self_update_discovery]" and @value="0"])' ) );
		self::assertSame( $expected_locked ? 1.0 : 0.0, $xpath->evaluate( 'count(//button[@id="ran-booster-save-self_update_discovery" and @disabled])' ) );
		self::assertSame( 'ran-booster-self-update-discovery-help', (string) $xpath->evaluate( 'string(//input[@id="ran-booster-self-update-discovery"]/@aria-describedby)' ) );
		self::assertStringContainsString( $expected_reason_fragment, (string) $xpath->evaluate( 'string(//*[@id="ran-booster-self-update-discovery-help"])' ) );

		if ( 'source_checkout' === $core_update_status['reason'] && 'default' === $discovery_field['source'] ) {
			$error_xpath = SettingsPageTest::general_view_xpath(
				array(
					'general_settings'   => array( 'self_update_discovery' => array_merge( $discovery_field, array( 'error' => 'invalid_code' ) ) ),
					'general_tokens'     => array( 'self_update_discovery' => 'tok' ),
					'general_scope'      => 'self_update_discovery',
					'core_update_status' => array(
						'effective_mode' => 'disabled',
						'reason'         => 'configuration_invalid',
					),
				)
			);
			self::assertStringStartsWith( 'Check for Booster core updates:', trim( (string) $error_xpath->evaluate( 'string(//*[@id="ran-booster-self-update-discovery-error"])' ) ) );
		}
	}

	/**
	 * @param null|Closure():(string|array{0:string,1:string}) $get_var
	 * @param null|Closure(string):bool                        $query
	 */
	private function set_wpdb( ?Closure $get_var = null, ?Closure $query = null ): object {
		$wpdb = new class( $get_var, $query ) {
			public string $options    = 'wp_options';
			public string $last_error = '';
			public function __construct( private ?Closure $get_var_cb, private ?Closure $query_cb ) {}
			public function prepare( string $sql ): string {
				return $sql;
			}
			public function get_var(): string {
				$result           = null === $this->get_var_cb ? 'a:0:{}' : ( $this->get_var_cb )();
				$this->last_error = is_array( $result ) ? $result[1] : '';
				return is_array( $result ) ? $result[0] : $result;
			}
			/** @return list<object> */
			public function get_results(): array {
				return array();
			}
			public function query( string $sql ): bool {
				return null === $this->query_cb || ( $this->query_cb )( $sql );
			}
		};
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Controlled wpdb boundary for view tests.
		$GLOBALS['wpdb'] = $wpdb;
		return $wpdb;
	}

	/** @param array<string, mixed> $document */
	private static function serialize_doc( array $document ): string {
		return serialize( $document ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Controlled fixture.
	}

	private function settings_dashboard(): Dashboard {
		$storage = $this->createStub( SecretsStorageProvisioner::class );
		$storage->method( 'status' )->willReturn( SecretsStorageProvisioningResult::unsupported( 'unused', 'Unused.' ) );
		$storage->method( 'recovery_state' )->willReturn( null );
		return SettingsPageTest::make_dashboard( $this->createStub( SecretsFile::class ), $this->createStub( Database::class ), $this->createStub( Booster::class ), $storage );
	}
}
