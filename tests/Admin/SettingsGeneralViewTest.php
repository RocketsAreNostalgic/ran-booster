<?php
/**
 * View rendering, HTMX scoped regions, OOB notices, autofocus, escaping, and constant-projection tests for General Settings.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\Attributes\{DataProvider, PreserveGlobalState, RunInSeparateProcess};
use PHPUnit\Framework\TestCase;
use RAN\{Booster, Dashboard};
use RAN\Admin\GitHubVisibility;
use RAN\Secrets\SecretsFile;
use RAN\Settings\GeneralPreferenceStore;
use RAN\Storage\Database;
use ReflectionProperty;

require_once dirname( __DIR__ ) . '/Support/PackageSourceGateWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Settings/GeneralPreferenceStoreWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

final class SettingsGeneralViewTest extends TestCase {

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit lifecycle override.
	protected function tearDown(): void {
		$_GET = array();
		unset( $_SERVER['HTTP_HX_REQUEST'], $_SERVER['QUERY_STRING'], $_SERVER['REQUEST_URI'], $GLOBALS['ran_booster_test_capabilities'], $GLOBALS['ran_booster_notice_scope_screen'], $GLOBALS['ran_booster_test_plugin_page_hookname'], $GLOBALS['ran_booster_test_environment_type'], $GLOBALS['ran_booster_test_home_url'] );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_scoped_htmx_regions_oob_core_dev_notice_and_translated_hook_prefix(): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		$GLOBALS['ran_booster_notice_scope_screen'] = null;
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
			public function get_var(): string {
				++$this->reads;
				if ( $this->fail_policy && 2 === $this->reads ) {
					$this->last_error = 'controlled';
				}
				return serialize( array_replace( array( 'self_update_discovery' => $this->enabled ), $this->document ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Controlled fixture.
			}
		};
		$dashboard       = $this->settings_dashboard();
		( new ReflectionProperty( Dashboard::class, 'admin_tabs' ) )->setValue( $dashboard, null );

		$off = $dashboard->render_general_settings_region( true );
		self::assertSame( 1, substr_count( $off, 'id="ran-booster-core-development-notice-slot" hx-swap-oob="true"' ) );
		self::assertStringNotContainsString( 'data-ran-booster-core-development-notice', $off );
		self::assertStringContainsString( 'id="ran-booster-general-region"', $off );

		foreach ( array(
			'self_update_discovery' => array( 'id="ran-booster-general-self_update_discovery"', 'id="ran-booster-history-rows"' ),
			'numeric'               => array( 'id="ran-booster-general-numeric"', 'hx-swap-oob' ),
			'hide_github'           => array( 'hx-target="#ran-booster-general-hide_github"', 'id="ran-booster-general-numeric"' ),
		) as $scope => list( $must_have, $must_not_have ) ) {
			$fragment = $dashboard->render_general_settings_region( true, $scope );
			self::assertStringContainsString( $must_have, $fragment, $scope );
			self::assertStringNotContainsString( $must_not_have, $fragment, $scope );
		}

		$GLOBALS['wpdb']->enabled = true;
		self::assertSame( 1, substr_count( $dashboard->render_general_settings_region( true ), 'data-ran-booster-core-development-notice' ) );
		$GLOBALS['wpdb']->reads       = 0;
		$GLOBALS['wpdb']->fail_policy = true;
		$unknown                      = $dashboard->render_general_settings_region( true );
		self::assertStringNotContainsString( 'hx-swap-oob', $unknown );
		self::assertStringContainsString( 'data-ran-booster-general-saved', $unknown );

		$GLOBALS['wpdb']->last_error  = '';
		$GLOBALS['wpdb']->fail_policy = false;
		$failure                      = $dashboard->render_general_settings_region( false );
		self::assertStringNotContainsString( 'data-ran-booster-general-saved', $failure );
		self::assertSame( 1, substr_count( $failure, 'data-ran-booster-core-development-notice' ) );

		$GLOBALS['ran_booster_test_plugin_page_hookname'] = static fn ( string $slug, string $parent_page ): string => 'ran-booster' === $parent_page ? 'propulseur_page_' . $slug : 'admin_page_' . $slug;
		self::assertSame( 1, substr_count( $dashboard->render_general_settings_region( true, 'self_update_discovery' ), 'data-ran-booster-core-development-notice' ) );

		$GLOBALS['ran_booster_test_capabilities'] = array_fill_keys( array( 'manage_options', 'manage_network_plugins' ), false );
		self::assertStringNotContainsString( 'data-ran-booster-core-development-notice', $dashboard->render_general_settings_region( false ) );

		$dev_branch = $this->xpath_of( $dashboard->render_general_settings_region( true, 'branch_sources' ) );
		self::assertSame( 1.0, $dev_branch->evaluate( 'count(//input[@id="ran-booster-branch-sources" and @checked and @disabled])' ) );
		self::assertSame( 0.0, $dev_branch->evaluate( 'count(//input[@type="hidden" and @name="ran_booster[preferences][branch_sources]"])' ) );

		$GLOBALS['ran_booster_test_environment_type'] = 'production';
		$GLOBALS['ran_booster_test_home_url']         = 'https://www.Example.COM:8443/wp/';
		$GLOBALS['wpdb']->document                    = array_combine( array( 'branch_sources', 'branch_sources_address' ), array( true, 'example.com:8443/wp' ) );
		self::assertStringContainsString( '<p>On for example.com:8443/wp</p>', $dashboard->render_general_settings_region( true, 'branch_sources' ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_native_general_saved_query_fails_closed_and_malformed_document_suppresses_it(): void {
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Controlled option row fixture.
		$GLOBALS['wpdb'] = new class() {
			public string $options = 'wp_options';
			public string $row     = 'a:0:{}';
			public function prepare( string $query, mixed ...$arguments ): string {
				unset( $arguments );
				return $query;
			}
			public function get_var(): string {
				return $this->row;
			}
		};
		$dashboard       = $this->settings_dashboard();
		$result_xpath    = '//*[@data-ran-booster-feedback]/*[@data-feedback-key="general_saved" and @data-intent="success" and @role="status"]';
		$initial_count   = $this->general_view( $dashboard->get_settings()['data'] )->evaluate( 'count(' . $result_xpath . ')' );
		self::assertSame( 0.0, $initial_count );

		$_GET['general_saved'] = '1';
		unset( $_SERVER['QUERY_STRING'], $_SERVER['REQUEST_URI'] );
		$missing_raw_count = $this->general_view( $dashboard->get_settings()['data'] )->evaluate( 'count(' . $result_xpath . ')' );
		self::assertSame( 0.0, $missing_raw_count );

		foreach ( array( '/wp-admin/admin.php?page=ran-booster-settings&general.saved=1', '/wp-admin/admin.php#tab?general_saved=1' ) as $bad_uri ) {
			$_SERVER['REQUEST_URI'] = $bad_uri;
			self::assertSame( 0.0, $this->general_view( $dashboard->get_settings()['data'] )->evaluate( 'count(' . $result_xpath . ')' ), $bad_uri );
		}
		$_SERVER['REQUEST_URI'] = '/wp-admin/admin.php?page=ran-booster-settings&general_saved=1#tab';
		self::assertSame( 'Settings saved.', $this->general_view( $dashboard->get_settings()['data'] )->evaluate( 'string(' . $result_xpath . ')' ) );
		unset( $_SERVER['REQUEST_URI'] );

		foreach ( array( 'page=ran-booster-settings&general.saved=1', 'page=ran-booster-settings&general+saved=1', 'page=ran-booster-settings&general%20saved=1', 'page=ran-booster-settings&general_saved=0&general.saved=1' ) as $bad_qs ) {
			$_SERVER['QUERY_STRING'] = $bad_qs;
			self::assertSame( 0.0, $this->general_view( $dashboard->get_settings()['data'] )->evaluate( 'count(' . $result_xpath . ')' ), $bad_qs );
		}
		$_SERVER['QUERY_STRING'] = 'page=ran-booster-settings&general_saved=1';
		self::assertSame( 'Settings saved.', $this->general_view( $dashboard->get_settings()['data'] )->evaluate( 'string(' . $result_xpath . ')' ) );

		$GLOBALS['wpdb']->row = 'malformed';
		$malformed            = $this->general_view( $dashboard->get_settings()['data'] );
		self::assertSame( 0.0, $malformed->evaluate( 'count(//*[@data-feedback-key="general_saved"])' ) );
		self::assertSame( 1.0, $malformed->evaluate( 'count(//*[@id="ran-booster-general-error" and contains(@class,"is-info") and not(@data-feedback-key)])' ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_locked_switches_autofocus_numeric_validation_db_transaction_error_and_escaping(): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		$field    = static fn ( bool|int $value, string $source = 'default', bool $locked = false, ?string $error = null ): array => array_combine( array( 'value', 'source', 'locked', 'error' ), array( $value, $source, $locked, $error ) );
		$bindings = array_combine(
			array( 'general_settings', 'general_tokens', 'general_feedback', 'general_errors', 'general_attempted', 'general_failed_scope', 'core_update_check_error', 'check_available', 'site_address' ),
			array(
				array_combine(
					array( 'hide_github', 'self_update_discovery', 'branch_sources', 'deployment_failure_emails', 'history_rows', 'history_days', 'max_download_bytes' ),
					array( $field( true, 'saved', false ), $field( false, 'code', true ), $field( false, 'code', true, 'invalid_code' ), $field( false, 'code', true ), $field( 2000, 'code', true, 'invalid_code' ), $field( 30 ), $field( 52428800 ) )
				),
				array( 'numeric' => 'tok"><script>alert(1)</script>' ),
				'Failure <script>alert("fb")</script>',
				array( 'history_days' => 'Invalid' ),
				array( 'history_days' => '"><script>alert("att")</script>' ),
				'numeric',
				'Check failed <script>alert("chk")</script>',
				true,
				'example.com/<script>alert("site")</script>',
			)
		);
		$xpath    = $this->general_view( $bindings );
		self::assertSame( 0.0, $xpath->evaluate( 'count(//script)' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//input[@type="hidden" and @name="ran_booster[preferences][hide_github]" and @value="0"])' ) );
		foreach ( array( 'self_update_discovery', 'branch_sources', 'deployment_failure_emails' ) as $locked ) {
			self::assertSame( 0.0, $xpath->evaluate( 'count(//input[@type="hidden" and @name="ran_booster[preferences][' . $locked . ']"])' ), $locked );
		}
		self::assertSame( 1.0, $xpath->evaluate( 'count(//input[@id="ran-booster-history-rows" and @disabled and @aria-invalid="true" and not(@autofocus)])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//input[@id="ran-booster-history-days" and @aria-invalid="true" and @autofocus])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//fieldset[legend="Core updates"]//*[@id="ran-booster-check-core-updates-error" and @data-ran-booster-ui-notice-intent="error" and @data-feedback-key="core_updates_check_failed" and @role="alert"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//form[@id="ran-booster-check-core-updates" and @data-ran-booster-submit-busy]//*[@data-ran-booster-submit-busy-status and @role="status"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//button[@form="ran-booster-check-core-updates" and @data-ran-booster-busy-label and @data-ran-booster-busy-message])' ) );

		$_SERVER['HTTP_HX_REQUEST'] = 'true';
		self::assertSame( 0.0, $this->general_view( $bindings )->evaluate( 'count(//*[@autofocus])' ) );
		unset( $_SERVER['HTTP_HX_REQUEST'] );

		$GLOBALS['ran_booster_general_preference_raw'] = 'a:0:{}';
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Controlled transaction boundary.
		$GLOBALS['wpdb'] = new class() {
			public string $options     = 'wp_options';
			public string $last_error  = '';
			public bool $fail_start_tx = false;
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
				return ! ( $this->fail_start_tx && 'START TRANSACTION' === $query );
			}
		};
		$store           = new GeneralPreferenceStore();
		$token           = $store->view_snapshot()['tokens']['numeric'];
		$submit_numeric  = function ( array $prefs ) use ( $store, $token ): array {
			$dash = $this->settings_dashboard();
			( new ReflectionProperty( Dashboard::class, 'github_visibility' ) )->setValue( $dash, new GitHubVisibility( $store, null, $GLOBALS['wpdb'] ) );
			self::assertFalse( $dash->post_save_general_settings( array_combine( array( 'scope', 'token', 'preferences' ), array( 'numeric', $token, $prefs ) ) ) );
			$data = $dash->get_settings()['data'];
			return array( $data, $this->general_view( $data ) );
		};

		list( $nojs_data, $nojs_xpath ) = $submit_numeric( array_combine( array( 'history_rows', 'history_days', 'max_download_mib' ), array( '', '30', '999' ) ) );
		self::assertFalse( $nojs_data['general_save_level_error'] );
		self::assertSame( 1.0, $nojs_xpath->evaluate( 'count(//form[@data-ran-booster-settings-scope="numeric" and @novalidate and not(contains(@action, "#"))])' ) );
		self::assertSame( 1.0, $nojs_xpath->evaluate( 'count(//input[@id="ran-booster-history-rows" and @aria-invalid="true" and @autofocus])' ) );
		self::assertSame( 1.0, $nojs_xpath->evaluate( 'count(//input[@id="ran-booster-history-days" and not(@aria-invalid) and not(@autofocus)])' ) );
		self::assertSame( 1.0, $nojs_xpath->evaluate( 'count(//div[@id="ran-booster-general-numeric-error" and not(@hidden) and @role="alert" and @data-ran-booster-field-summary-only and not(@data-ran-booster-save-level-error)])' ) );
		self::assertSame( 2.0, $nojs_xpath->evaluate( 'count(//ul[@data-ran-booster-field-error-summary]/li/a)' ) );

		$GLOBALS['wpdb']->fail_start_tx = true;
		foreach ( array(
			array( array( '50', '30', '50' ), 0.0 ),
			array( array( '', '30', '999' ), 2.0 ),
		) as list( $vals, $summary_links ) ) {
			list( $tx_data, $tx_xpath ) = $submit_numeric( array_combine( array( 'history_rows', 'history_days', 'max_download_mib' ), $vals ) );
			self::assertTrue( $tx_data['general_save_level_error'] );
			self::assertSame( 1.0, $tx_xpath->evaluate( 'count(//div[@id="ran-booster-general-numeric-error" and not(@hidden) and @role="alert" and @data-ran-booster-save-level-error and not(@data-ran-booster-field-summary-only)])' ) );
			self::assertSame( $summary_links, $tx_xpath->evaluate( 'count(//ul[@data-ran-booster-field-error-summary]/li/a)' ) );
		}
	}

	/** @return array<string, array{mixed, bool, string, bool, bool, list<string>, list<string>}> */
	public static function download_limit_display_cases(): array {
		return array(
			'unset default'    => array( null, false, '50', false, false, array( '200 MiB', '52428800' ), array( 'Invalid; archive downloads blocked' ) ),
			'valid constant'   => array( 20 * 1024 * 1024, true, '20', true, false, array( '80 MiB', '20971520' ), array( 'Invalid; archive downloads blocked' ) ),
			'invalid constant' => array( false, true, '', true, true, array( 'Invalid; archive downloads blocked', 'Download limit: unavailable (invalid constant).' ), array( '200 MiB', 'About branch package limits', '52428800', 'Download limit: 50 MiB.' ) ),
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
		$xpath = $this->general_view( array_combine( array( 'general_settings', 'general_tokens', 'general_scope', 'general_save_succeeded', 'general_feedback', 'general_failed_scope', 'general_save_level_error' ), array( ( new GeneralPreferenceStore() )->projection(), array( 'numeric' => 'token' ), 'numeric', $invalid ? false : null, $invalid ? 'Settings could not be saved.' : null, $invalid ? 'numeric' : null, $invalid ) ) );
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

	public function test_mutable_release_risk_anchor_and_settings_card_prominent_disclosure_and_escaping(): void {
		$xpath = $this->general_view( array_combine( array( 'general_settings', 'general_tokens', 'general_scope' ), array( array( 'mutable_release_auto_updates' => array_combine( array( 'value', 'source', 'locked', 'error' ), array( false, 'default', false, null ) ) ), array( 'mutable_release_auto_updates' => 'tok' ), 'mutable_release_auto_updates' ) ) );
		self::assertStringContainsString( 'admin.php?page=ran-booster&tab=documentation#ran-booster-automatic-release-updates', (string) $xpath->evaluate( 'string(//p[@id="ran-booster-mutable-release-auto-updates-description"]/a/@href)' ) );

		$tabs = array();
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/documentation.php';
		$docs_xpath = $this->xpath_of( (string) ob_get_clean() );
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
		$card_xpath = $this->xpath_of( (string) ob_get_clean() );
		unset( $card_id, $card_modifier, $card_title, $card_description, $card_badge, $card_open, $card_body, $card_attributes );
		self::assertSame( 0.0, $card_xpath->evaluate( 'count(//script)' ) );
		self::assertSame( 1.0, $card_xpath->evaluate( 'count(//div[@data-ran-booster-ui-disclosure-density="prominent"]/details[@data-ran-booster-ui-disclosure-fallback and @open][summary//*[@data-ran-booster-ui-disclosure-heading] and summary//*[@data-ran-booster-ui-disclosure-meta]]/div[@data-ran-booster-ui-disclosure-content])' ) );
	}

	/** @param array<string,mixed> $bindings */
	private function general_view( array $bindings ): \DOMXPath {
		$defaults = array_combine(
			array( 'general_settings', 'general_tokens', 'general_scope', 'general_token', 'general_feedback', 'general_errors', 'general_attempted', 'general_failed_scope', 'general_save_succeeded', 'github_visibility', 'core_update_status', 'check_available', 'native_update_url', 'development_site', 'site_address' ),
			array( array(), array(), 'all', 'token', null, array(), array(), null, null, array_combine( array( 'eligible', 'hidden', 'reason' ), array( true, false, '' ) ), array(), false, null, false, 'example.com/wp' )
		);
		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Binds caller-supplied view variables as Dashboard does.
		extract( array_replace( $defaults, $bindings ) );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/settings-general.php';
		return $this->xpath_of( (string) ob_get_clean() );
	}

	private function xpath_of( string $html ): \DOMXPath {
		$dom             = new \DOMDocument();
		$previous_errors = libxml_use_internal_errors( true );
		$dom->loadHTML( '<?xml encoding="UTF-8">' . $html );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous_errors );
		return new \DOMXPath( $dom );
	}

	private function settings_dashboard(): Dashboard {
		$storage = $this->createStub( \RAN\Secrets\SecretsStorageProvisioner::class );
		$storage->method( 'status' )->willReturn( \RAN\Secrets\SecretsStorageProvisioningResult::unsupported( 'unused', 'Unused.' ) );
		$storage->method( 'recovery_state' )->willReturn( null );
		return SettingsPageTest::make_dashboard( $this->createStub( SecretsFile::class ), $this->createStub( Database::class ), $this->createStub( Booster::class ), $storage );
	}
}
