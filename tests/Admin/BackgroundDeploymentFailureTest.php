<?php
/**
 * Tests for background deployment failure notices, emails and package rows.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

require_once dirname( __DIR__ ) . '/Support/WpThemeStub.php';
require_once dirname( __DIR__ ) . '/Deployment/AttemptRepositoryDatabase.php';
require_once dirname( __DIR__ ) . '/Support/RepositoryAdminWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Deployment/PackageMutationGuardWordPressFunctions.php';
require_once __DIR__ . '/BackgroundDeploymentFailureWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Activity/ActivityConnection.php';
require_once dirname( __DIR__ ) . '/Activity/ActivityWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Settings/GeneralPreferenceStoreWordPressFunctions.php';

use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RAN\Activity\ActivityStore;
use RAN\Admin\AdminTabRegistry;
use RAN\Admin\BackgroundDeploymentFailureEmail;
use RAN\Admin\BackgroundDeploymentFailureMonitor;
use RAN\Admin\DeploymentAdminController;
use RAN\Admin\DeploymentAdminPresenter;
use RAN\Admin\ManagedPluginFailureRows;
use RAN\Admin\ProviderTabLinks;
use RAN\AdoptionIdentity;
use RAN\Dashboard;
use RAN\Deployment\DeploymentAttempt;
use RAN\Deployment\DeploymentOutcome;
use RAN\Deployment\DeploymentPolicy;
use RAN\Deployment\DeploymentRequest;
use RAN\ManagedRepository;
use RAN\Plugin;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\Settings\GeneralPreferenceStore;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\Tests\Activity\ActivityConnection;
use RAN\Tests\Support\AssertsMarkupStrings;
use RAN\Tests\Support\CapturesBoosterLog;
use RAN\Theme;

/** Contracts for background deployment failure monitoring, notices, plugin rows, dismissal, and emails. */
final class BackgroundDeploymentFailureTest extends TestCase {
	use AssertsMarkupStrings;
	use CapturesBoosterLog;

	/** @var list<string> */
	private const array RESET_GLOBALS = array(
		'ran_booster_package_mutation_guard_file_mods',
		'ran_booster_package_mutation_guard_contexts',
		'ran_booster_activity_options',
		'ran_booster_repository_admin_allowed',
		'ran_booster_repository_admin_capabilities',
		'ran_booster_repository_admin_nonce_valid',
		'ran_booster_repository_admin_user_id',
		'ran_booster_repository_admin_user_meta',
		'ran_booster_repository_admin_user_meta_write_fails',
		'ran_booster_background_failure_actions',
		'ran_booster_background_failure_site_options',
		'ran_booster_background_failure_options',
		'ran_booster_background_failure_mail',
		'ran_booster_background_failure_mail_result',
		'ran_booster_background_failure_doing_cron',
		'ran_booster_background_failure_email_filter',
		'ran_booster_background_failure_filter_context',
		'ran_booster_general_preference_raw',
		'ran_booster_general_preference_cached_option',
		'ran_booster_general_preference_reads',
	);

	private ActivityConnection $activity_db;
	/** @var array<string, Plugin> */
	private array $managed_plugins = array();
	/** @var array<string, Theme> */
	private array $managed_themes = array();
	/** @var list<array{identifier:string,slug:string,provider:string,credential_id:?string,adoption_token:string}> */
	private array $unavailable_plugins = array();
	/** @var list<array{identifier:string,slug:string,provider:string,credential_id:?string,adoption_token:string}> */
	private array $unavailable_themes = array();

	#[Before]
	protected function set_up(): void {
		$this->clear_test_globals();
		$this->activity_db         = new ActivityConnection();
		$this->managed_plugins     = array();
		$this->managed_themes      = array();
		$this->unavailable_plugins = array();
		$this->unavailable_themes  = array();

		$GLOBALS['ran_booster_activity_options']                       = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
		$GLOBALS['ran_booster_repository_admin_allowed']               = true;
		$GLOBALS['ran_booster_repository_admin_capabilities']          = array(
			'manage_options' => true,
			'update_plugins' => true,
		);
		$GLOBALS['ran_booster_repository_admin_nonce_valid']           = true;
		$GLOBALS['ran_booster_repository_admin_user_id']               = 17;
		$GLOBALS['ran_booster_repository_admin_user_meta']             = array();
		$GLOBALS['ran_booster_repository_admin_user_meta_write_fails'] = false;
		$GLOBALS['ran_booster_background_failure_actions']             = array();
		$GLOBALS['ran_booster_background_failure_site_options']        = array( 'admin_email' => 'admin@example.test' );
		$GLOBALS['ran_booster_background_failure_options']             = array( 'blogname' => 'Example &amp; Site' );
		$GLOBALS['ran_booster_background_failure_mail']                = array();
		$GLOBALS['ran_booster_background_failure_mail_result']         = true;
		$GLOBALS['ran_booster_background_failure_doing_cron']          = false;
	}

	#[After]
	protected function tear_down(): void {
		$this->stop_log_capture();
		unset( $_POST['state'] );
		$this->clear_test_globals();
	}

	public function test_monitor_reads_shared_deciding_outcomes_across_manual_webhook_and_stuck_runs(): void {
		$cleared               = $this->plugin( 'example' );
		$manual                = $this->plugin( 'manual-only' );
		$affected              = $this->plugin( 'affected' );
		$stuck                 = $this->plugin( 'stuck-plugin' );
		$uncertain             = $this->theme( 'uncertain' );
		$resolved              = $this->plugin( 'resolved' );
		$this->managed_plugins = array(
			(string) $cleared->get_identifier()  => $cleared,
			(string) $manual->get_identifier()   => $manual,
			(string) $affected->get_identifier() => $affected,
			(string) $stuck->get_identifier()    => $stuck,
			(string) $resolved->get_identifier() => $resolved,
		);
		$this->managed_themes  = array( (string) $uncertain->get_identifier() => $uncertain );

		$this->activity_db->read_results = array(
			array(
				$this->activity_row( 2, 'new-success', 'plugin', $cleared, 'succeeded', DeploymentOutcome::CODE_DEPLOYED, 'webhook' ),
				$this->activity_row( 3, 'manual-failure', 'plugin', $manual, 'failed', DeploymentOutcome::CODE_PROVIDER_ACCESS_DENIED, 'manual' ),
				$this->activity_row( 4, 'current-failure', 'plugin', $affected, 'failed', DeploymentOutcome::CODE_PROVIDER_CREDENTIAL_REJECTED, 'webhook' ),
				$this->activity_row( 5, 'uncertain', 'theme', $uncertain, 'incomplete', DeploymentOutcome::CODE_INTERRUPTED, 'webhook', deployment_state: 'needs_attention' ),
				$this->activity_row( 6, 'stuck', 'plugin', $stuck, 'incomplete', null, 'webhook', deployment_state: 'running' ),
				$this->activity_row( 7, 'resolved', 'plugin', $resolved, 'succeeded', DeploymentOutcome::CODE_DEPLOYED, 'webhook' ),
			),
		);

		$monitor  = $this->monitor();
		$failures = $monitor->failures();

		self::assertSame( array( 'stuck-plugin', 'uncertain', 'affected', 'manual-only' ), array_column( $failures, 'package_slug' ) );
		self::assertSame( array( 'running', null, null ), array( $failures[0]['state'], $failures[0]['outcome_code'], $failures[0]['credential_id'] ) );
		self::assertSame( array( 'needs_attention', 'profile_123', 'failed' ), array( $failures[1]['state'], $failures[2]['credential_id'], $failures[3]['state'] ) );
		self::assertNull( $monitor->for_package( 'plugin', 'example' ) );
		self::assertNull( $monitor->for_package( 'plugin', 'resolved' ) );
		foreach ( array( 'affected', 'manual-only', 'stuck-plugin' ) as $slug ) {
			self::assertSame( $slug, $monitor->for_package( 'plugin', $slug )['package_slug'] ?? null );
		}
		self::assertNotNull( $monitor->fingerprint() );
	}

	public function test_refusals_raise_no_notice_and_send_no_email(): void {
		$plugin                          = $this->plugin( 'example' );
		$this->managed_plugins           = array( (string) $plugin->get_identifier() => $plugin );
		$this->activity_db->read_results = array( array() );
		$monitor                         = $this->monitor();

		self::assertSame( array(), $monitor->failures() );
		self::assertNull( $monitor->for_package( 'plugin', 'example' ) );
		self::assertNull( $monitor->fingerprint() );

		$email = new BackgroundDeploymentFailureEmail();
		foreach ( array(
			DeploymentOutcome::CODE_LOCK_UNAVAILABLE,
			DeploymentOutcome::CODE_POLICY_BLOCKED,
			DeploymentOutcome::CODE_PROVIDER_RATE_LIMITED,
			DeploymentOutcome::CODE_PROVIDER_SELECTION_CHANGED,
			DeploymentOutcome::CODE_SOURCE_PAUSED,
			DeploymentOutcome::CODE_STALE_EVENT,
		) as $index => $code ) {
			self::assertFalse( $email->notify( DeploymentAttempt::from_database( $this->row( $index + 1, 'refusal-' . $code, 'example', 'webhook', $code ) ) ), $code );
		}
		self::assertCount( 0, $GLOBALS['ran_booster_background_failure_mail'] );
	}

	public function test_notice_is_administrator_only_escaped_request_deduplicated_and_dismissible_per_user(): void {
		$this->seed_plugin_failure( 'affected', DeploymentOutcome::CODE_PROVIDER_CREDENTIAL_REJECTED );
		$monitor = $this->monitor();
		$notice  = new DeploymentAdminPresenter( $monitor );

		self::assertTrue( $notice->should_render() );
		$this->activity_db->read_results = array();

		ob_start();
		$notice->render();
		$notice->render();
		$html = (string) ob_get_clean();

		self::assertSame( 1, substr_count( $html, 'data-ran-booster-background-failure-notice' ) );
		self::assert_contains_all( $html, array( 'RAN Booster update failed', 'tab=troubleshooting&amp;panel=activity', 'tab=gh&amp;view=credentials&amp;replace_credential=profile_123' ) );
		self::assert_omits_all( $html, array( 'secret-canary', 'Acknowledge this incident', 'class="button', 'hide-if-no-js' ) );

		self::assertSame( 1, preg_match( '/data-ran-booster-notice-state="([^"]+)"/', $html, $matches ) );
		$_POST['state'] = $matches[1] ?? '';
		self::assertTrue( $this->controller( $monitor )->handle()['success'] );
		self::assertFalse( ( new DeploymentAdminPresenter( $monitor ) )->should_render() );

		$GLOBALS['ran_booster_repository_admin_user_id'] = 18;
		self::assertTrue( ( new DeploymentAdminPresenter( $monitor ) )->should_render() );

		$GLOBALS['ran_booster_repository_admin_capabilities']['manage_options'] = false;
		self::assertSame( '', $this->render_notice( $monitor ) );
	}

	public function test_stuck_running_run_renders_still_running_copy_in_notice_and_plugin_row_without_credential_link(): void {
		$this->seed_plugin_failure( 'example', null, id: 4, correlation: 'stuck', status: 'incomplete', deployment_state: 'running' );
		$monitor     = $this->monitor();
		$notice_html = $this->render_notice( $monitor );

		self::assert_contains_all( $notice_html, array( 'RAN Booster update failed', 'Still running. Review it in Activity.', 'Review deployment</a>' ) );
		self::assertStringNotContainsString( 'Replace credential</a>', $notice_html );

		$row_html = $this->render_plugin_row( 'example/example.php', $monitor );
		self::assert_contains_all( $row_html, array( 'RAN Booster update failed', 'Still running. Review it in <a href="https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=troubleshooting&amp;panel=activity&amp;attempt=4&amp;reference=', '>Activity</a>.' ) );
		self::assert_omits_all( $row_html, array( 'Review deployment</a>', 'Replace credential</a>' ) );

		$GLOBALS['ran_booster_repository_admin_capabilities']['manage_options'] = false;
		$unauthorized_row_html = $this->invoke_plugin_row_hook( 'example/example.php' );
		self::assertStringContainsString( 'Still running. Review it in Activity.', $unauthorized_row_html );
		self::assertStringNotContainsString( '<a ', $unauthorized_row_html );
	}

	public function test_file_mods_disabled_keeps_the_failure_notice_deployment_link(): void {
		$this->seed_plugin_failure( 'example', DeploymentOutcome::CODE_PROVIDER_CREDENTIAL_REJECTED );
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = false;
		$html = $this->render_notice();

		self::assertStringContainsString( 'Review deployment</a>', $html );
		self::assert_omits_all( $html, array( 'replace_credential=', 'Replace credential</a>' ) );
	}

	public function test_dismissal_rejects_stale_state_unauthorized_invalid_nonce_and_persistence_failure(): void {
		$first                           = $this->plugin( 'first' );
		$second                          = $this->plugin( 'second' );
		$this->managed_plugins           = array(
			(string) $first->get_identifier()  => $first,
			(string) $second->get_identifier() => $second,
		);
		$first_row                       = $this->activity_row( 1, 'first', 'plugin', $first, 'failed', DeploymentOutcome::CODE_PROVIDER_CREDENTIAL_REJECTED, 'webhook' );
		$second_row                      = $this->activity_row( 2, 'second', 'plugin', $second, 'failed', DeploymentOutcome::CODE_PROVIDER_CREDENTIAL_REJECTED, 'webhook' );
		$this->activity_db->read_results = array( array( $first_row ) );
		$_POST['state']                  = \wp_create_nonce( DeploymentAdminController::NONCE_ACTION . ':' . $this->monitor()->fingerprint() );
		$this->activity_db->read_results = array( array( $second_row, $first_row ) );
		self::assertSame( 409, $this->controller( $this->monitor() )->handle()['status'] );
		self::assertSame( array(), $GLOBALS['ran_booster_repository_admin_user_meta'] );

		$this->seed_plugin_failure( 'affected', DeploymentOutcome::CODE_PROVIDER_CREDENTIAL_REJECTED );
		$monitor        = $this->monitor();
		$controller     = $this->controller( $monitor );
		$_POST['state'] = \wp_create_nonce( DeploymentAdminController::NONCE_ACTION . ':' . $monitor->fingerprint() );

		$GLOBALS['ran_booster_repository_admin_capabilities']['manage_options'] = false;
		self::assertSame( 403, $controller->handle()['status'] );
		$GLOBALS['ran_booster_repository_admin_capabilities']['manage_options'] = true;
		$GLOBALS['ran_booster_repository_admin_nonce_valid']                    = false;
		self::assertThat( $controller->handle()['status'], self::identicalTo( 403 ) );
		$GLOBALS['ran_booster_repository_admin_nonce_valid']           = true;
		$GLOBALS['ran_booster_repository_admin_user_meta_write_fails'] = true;
		self::assertSame( 500, $controller->handle()['status'] );
	}

	public function test_notice_keeps_unavailable_history_stable_until_the_next_request(): void {
		$plugin                          = $this->plugin( 'affected' );
		$this->managed_plugins           = array( (string) $plugin->get_identifier() => $plugin );
		$this->activity_db->read_failure = new \RuntimeException( 'Activity unavailable.' );
		$notice                          = new DeploymentAdminPresenter( $this->monitor() );

		self::assertFalse( $notice->should_render() );
		$this->activity_db->read_failure = null;
		$this->activity_db->read_results = array(
			array( $this->activity_row( 1, 'affected', 'plugin', $plugin, 'failed', DeploymentOutcome::CODE_PROVIDER_CREDENTIAL_REJECTED, 'webhook' ) ),
		);
		self::assertFalse( $notice->should_render() );
		self::assertTrue( ( new DeploymentAdminPresenter( $this->monitor() ) )->should_render() );
	}

	public function test_plugin_screen_registers_and_renders_native_failure_row_boundaries(): void {
		$this->seed_plugin_failure( 'example', DeploymentOutcome::CODE_PROVIDER_CREDENTIAL_REJECTED );
		$html = $this->render_plugin_row( 'example/example.php' );

		self::assert_contains_all( $html, array( 'plugin-update-tr', 'class="notice notice-error update-message inline notice-alt"', 'RAN Booster update failed', 'Git provider rejected', 'Replace credential', 'tab=gh&amp;view=credentials&amp;replace_credential=profile_123' ) );
		self::assertSame( 1, substr_count( $html, '<a ' ) );
		self::assert_omits_all( $html, array( 'data-ran-booster-ui-notice', 'Review deployment</a>' ) );

		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = false;
		$locked = $this->invoke_plugin_row_hook( 'example/example.php' );
		self::assertStringContainsString( 'Review deployment</a>', $locked );
		self::assertSame( 1, substr_count( $locked, '<a ' ) );
		self::assert_omits_all( $locked, array( 'replace_credential=', 'Replace credential</a>' ) );

		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = true;
		$render_outcome = function ( string $code, bool $manage_options = true ): string {
			$GLOBALS['ran_booster_repository_admin_capabilities'] = array(
				'manage_options'   => $manage_options,
				'update_plugins'   => true,
				'activate_plugins' => $manage_options,
			);
			$this->seed_plugin_failure( 'example', $code, id: 2, correlation: 'row-' . $code );
			return $this->render_plugin_row( 'example/example.php' );
		};

		$linked = $render_outcome( DeploymentOutcome::CODE_ARCHIVE_COMPRESSED_TOO_LARGE );
		self::assertStringContainsString( 'Download limits in Booster Settings</a>', $linked );
		self::assertSame( 1, substr_count( $linked, '<a ' ) );
		self::assert_omits_all( $linked, array( 'Review deployment</a>', 'Replace credential</a>' ) );

		foreach ( array( DeploymentOutcome::CODE_UPGRADER_FAILED, DeploymentOutcome::CODE_PROVIDER_REQUEST_INVALID, DeploymentOutcome::CODE_PROVIDER_REPOSITORY_MISSING ) as $fallback_code ) {
			$fallback = $render_outcome( $fallback_code );
			self::assertStringContainsString( 'Review deployment</a>', $fallback, $fallback_code );
			self::assertSame( 1, substr_count( $fallback, '<a ' ), $fallback_code );
			self::assertStringNotContainsString( 'Replace credential</a>', $fallback, $fallback_code );
		}

		$restricted = $render_outcome( DeploymentOutcome::CODE_PROVIDER_CREDENTIAL_REJECTED, false );
		self::assertStringContainsString( 'Git provider rejected', $restricted );
		self::assertStringNotContainsString( '<a ', $restricted );

		// Deactivated non-GitHub provider falls through to attempt-specific Activity instead of Overview.
		$deactivated_links                                    = new ProviderTabLinks( static fn (): AdminTabRegistry => new AdminTabRegistry( new ProviderRegistry() ) );
		$GLOBALS['ran_booster_repository_admin_capabilities'] = array(
			'manage_options'   => true,
			'update_plugins'   => true,
			'activate_plugins' => true,
		);
		$this->seed_plugin_failure( 'bb-plugin', DeploymentOutcome::CODE_PROVIDER_CREDENTIAL_REJECTED, id: 3, correlation: 'bb-rejected', provider: 'bb' );
		$deactivated_row = $this->render_plugin_row( 'bb-plugin/bb-plugin.php', links: $deactivated_links );
		self::assert_contains_all( $deactivated_row, array( 'Review deployment</a>', 'tab=troubleshooting&amp;panel=activity&amp;attempt=3&amp;reference=' ) );
		self::assertSame( 1, substr_count( $deactivated_row, '<a ' ) );
		self::assert_omits_all( $deactivated_row, array( 'Replace credential</a>', 'tab=overview' ) );

		$GLOBALS['ran_booster_repository_admin_capabilities']['manage_options'] = false;
		self::assertStringNotContainsString( '<a ', $this->invoke_plugin_row_hook( 'bb-plugin/bb-plugin.php' ) );
	}

	public function test_email_sends_for_unattended_webhook_and_bulk_runs_with_neutral_copy_and_respects_toggle(): void {
		$email   = new BackgroundDeploymentFailureEmail( new GeneralPreferenceStore() );
		$webhook = DeploymentAttempt::from_database( $this->row( 1, 'affected', 'example', 'webhook', DeploymentOutcome::CODE_PROVIDER_CREDENTIAL_REJECTED ) );

		self::assertTrue( $email->notify( $webhook ) );
		self::assertCount( 1, $GLOBALS['ran_booster_background_failure_mail'] );
		$sent = $GLOBALS['ran_booster_background_failure_mail'][0];
		self::assertSame( array( 'admin@example.test', '[Example & Site] A RAN Booster update failed' ), array( $sent['to'], $sent['subject'] ) );
		self::assert_contains_all( $sent['message'], array( 'RAN Booster could not deploy example (plugin) from GH.', 'Git provider rejected', 'Activity ID:', 'Review deployment activity:' ) );
		self::assert_omits_all( $sent['message'], array( 'profile_123', 'secret-canary' ) );

		// Interactive single manual Reinstall sends no email; cron bulk Reinstall does.
		$manual = DeploymentAttempt::from_database( $this->row( 2, 'manual-failure', 'example', 'manual', DeploymentOutcome::CODE_PROVIDER_CREDENTIAL_REJECTED ) );
		self::assertFalse( $email->notify( $manual ) );
		$GLOBALS['ran_booster_background_failure_doing_cron'] = true;
		self::assertTrue( $email->notify( $manual ) );
		self::assertCount( 2, $GLOBALS['ran_booster_background_failure_mail'] );
		self::assertSame( '[Example & Site] A RAN Booster update failed', $GLOBALS['ran_booster_background_failure_mail'][1]['subject'] );

		// Succeeded and running attempts send no email.
		$running = array_merge(
			$this->row( 4, 'stuck', 'example', 'webhook', DeploymentOutcome::CODE_PROVIDER_CREDENTIAL_REJECTED ),
			array(
				'state'        => 'running',
				'outcome_code' => null,
				'finished_at'  => null,
			)
		);
		self::assertFalse( $email->notify( DeploymentAttempt::from_database( $this->row( 3, 'success', 'example', 'webhook', DeploymentOutcome::CODE_DEPLOYED ) ) ) );
		self::assertFalse( $email->notify( DeploymentAttempt::from_database( $running ) ) );
		self::assertCount( 2, $GLOBALS['ran_booster_background_failure_mail'] );

		// Disabling emails in General Settings suppresses email while leaving notices active.
		$GLOBALS['ran_booster_general_preference_raw'] = \RAN\Settings\maybe_serialize( array( 'deployment_failure_emails' => false ) );
		unset( $GLOBALS['ran_booster_general_preference_cached_option'] );
		self::assertFalse( $email->notify( $webhook ) );
		self::assertFalse( $email->notify( $manual ) );
		self::assertCount( 2, $GLOBALS['ran_booster_background_failure_mail'] );

		$this->seed_plugin_failure( 'example', DeploymentOutcome::CODE_PROVIDER_CREDENTIAL_REJECTED );
		self::assertTrue( ( new DeploymentAdminPresenter( $this->monitor() ) )->should_render() );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	#[TestWith( array( false, true, false ), 'false constant overrides saved on' )]
	#[TestWith( array( true, false, true ), 'true constant overrides saved off' )]
	#[TestWith( array( 'no', false, true ), 'invalid string falls back to on' )]
	#[TestWith( array( 0, false, true ), 'invalid integer falls back to on' )]
	public function test_failure_email_constant_controls_notification_delivery( mixed $constant_value, bool $saved_value, bool $expected_sent ): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		define( 'RAN_BOOSTER_DEPLOYMENT_FAILURE_EMAILS', $constant_value );
		$GLOBALS['ran_booster_general_preference_raw'] = \RAN\Settings\maybe_serialize( array( 'deployment_failure_emails' => $saved_value ) );
		unset( $GLOBALS['ran_booster_general_preference_cached_option'] );

		$attempt = DeploymentAttempt::from_database( $this->row( 1, 'constant-override', 'example', 'webhook', DeploymentOutcome::CODE_PROVIDER_CREDENTIAL_REJECTED ) );

		self::assertSame( $expected_sent, ( new BackgroundDeploymentFailureEmail() )->notify( $attempt ) );
		self::assertCount( $expected_sent ? 1 : 0, $GLOBALS['ran_booster_background_failure_mail'] );
	}

	public function test_email_filter_receives_no_source_code_even_from_an_extended_row(): void {
		foreach ( array( 'api.abuse_detected', 'secret_orchid' ) as $sentinel ) {
			$inputs = null;
			$GLOBALS['ran_booster_background_failure_email_filter'] = static function ( mixed $email, mixed $context ) use ( &$inputs ): mixed {
				$inputs = array( $email, $context );
				return $email;
			};
			$row                = $this->row( 1, 'affected', 'example', 'webhook', DeploymentOutcome::CODE_PROVIDER_REQUEST_INVALID );
			$row['source_code'] = $sentinel;
			self::assertTrue( ( new BackgroundDeploymentFailureEmail() )->notify( DeploymentAttempt::from_database( $row ) ) );
			self::assertIsArray( $inputs );
			self::assertStringContainsString( 'example', $inputs[0]['message'] );
			self::assertSame( array( 'example', 'provider_request_invalid' ), array( $inputs[1]['package_slug'], $inputs[1]['outcome_code'] ) );
			foreach ( array( $inputs[0], $inputs[1], $GLOBALS['ran_booster_background_failure_mail'] ) as $sink ) {
				$export = \RAN\Admin\wp_json_encode( $sink );
				self::assertIsString( $export );
				self::assert_omits_all( $export, array( 'source_code', $sentinel ) );
			}
		}
	}

	public function test_monitor_and_notice_include_unavailable_managed_packages_missing_from_disk(): void {
		$token                           = AdoptionIdentity::create( 'gh', 'R_missing' );
		$this->unavailable_plugins       = array(
			array(
				'identifier'     => 'missing-plugin/missing-plugin.php',
				'slug'           => 'missing-plugin',
				'provider'       => 'gh',
				'credential_id'  => 'profile_missing',
				'adoption_token' => $token,
			),
		);
		$this->activity_db->read_results = array(
			array(
				$this->raw_activity_row( 12, 'missing-disk', 'plugin', 'missing-plugin/missing-plugin.php', 'missing-plugin', 'gh', $token, 'incomplete', DeploymentOutcome::CODE_RESTORATION_UNCERTAIN, 'webhook', 'needs_attention', 'deployment.needs_attention', '2026-07-23 12:12:30' ),
			),
		);

		$monitor  = $this->monitor();
		$failures = $monitor->failures();
		self::assertCount( 1, $failures );
		self::assertSame( array( 'missing-plugin', 'needs_attention', 'profile_missing' ), array( $failures[0]['package_slug'], $failures[0]['state'], $failures[0]['credential_id'] ) );
		self::assertTrue( ( new DeploymentAdminPresenter( $monitor ) )->should_render() );
		self::assert_contains_all( $this->render_notice( $monitor ), array( 'RAN Booster update failed', 'missing-plugin', 'Review deployment' ) );
	}

	public function test_monitor_preserves_unavailable_activity_signal_and_logs_bounded_diagnostic(): void {
		$plugin                          = $this->plugin( 'example' );
		$this->managed_plugins           = array( (string) $plugin->get_identifier() => $plugin );
		$this->activity_db->read_results = array( array() );
		self::assertSame( array(), $this->monitor()->failures() );

		$this->start_log_capture();
		$this->activity_db->read_results = array( false );
		$unavailable                     = $this->monitor();

		self::assertSame( array(), $unavailable->failures() );
		self::assertNull( $unavailable->fingerprint() );
		self::assertSame( array(), $unavailable->failures(), 'Cached unavailable status must not re-log in the same request.' );
		$lines = $this->captured_log_lines();
		self::assertCount( 1, $lines );
		self::assert_contains_all( $lines[0], array( 'background deployment failure status unavailable', '"step":"background_failure_status"', '"outcome_code":"activity_unavailable"' ) );
	}

	private function clear_test_globals(): void {
		foreach ( self::RESET_GLOBALS as $key ) {
			unset( $GLOBALS[ $key ] );
		}
	}

	private function controller( BackgroundDeploymentFailureMonitor $monitor ): DeploymentAdminController {
		return new DeploymentAdminController( $this->createStub( Dashboard::class ), monitor: $monitor );
	}

	private function seed_plugin_failure( string $slug, ?string $outcome, int $id = 1, string $correlation = 'affected', string $status = 'failed', ?string $deployment_state = null, string $provider = 'gh' ): void {
		$plugin                          = $this->plugin( $slug, $provider );
		$this->managed_plugins           = array( (string) $plugin->get_identifier() => $plugin );
		$this->activity_db->read_results = array(
			array( $this->activity_row( $id, $correlation, 'plugin', $plugin, $status, $outcome, 'webhook', $deployment_state ) ),
		);
	}

	private function render_notice( ?BackgroundDeploymentFailureMonitor $monitor = null ): string {
		ob_start();
		( new DeploymentAdminPresenter( $monitor ?? $this->monitor() ) )->render();

		return (string) ob_get_clean();
	}

	private function render_plugin_row( string $plugin_file, ?BackgroundDeploymentFailureMonitor $monitor = null, ?ProviderTabLinks $links = null ): string {
		$GLOBALS['ran_booster_background_failure_actions'] = array();
		( new ManagedPluginFailureRows( $this->plugin_repository(), $monitor ?? $this->monitor(), $links ) )->register();

		return $this->invoke_plugin_row_hook( $plugin_file );
	}

	private function invoke_plugin_row_hook( string $plugin_file ): string {
		$hooks = $GLOBALS['ran_booster_background_failure_actions'][ 'after_plugin_row_' . $plugin_file ] ?? array();
		self::assertCount( 1, $hooks );
		ob_start();
		$hooks[0]['callback']( $plugin_file );

		return (string) ob_get_clean();
	}

	private function monitor(): BackgroundDeploymentFailureMonitor {
		return new BackgroundDeploymentFailureMonitor( new ActivityStore( $this->activity_db ), $this->plugin_repository(), $this->theme_repository(), new ProviderRegistry() );
	}

	private function plugin_repository(): PluginRepository {
		$repository = $this->createStub( PluginRepository::class );
		$repository->method( 'all_booster_plugins' )->willReturn( $this->managed_plugins );
		$repository->method( 'unavailable_managed_adoption_records' )->willReturn( $this->unavailable_plugins );

		return $repository;
	}

	private function theme_repository(): ThemeRepository {
		$repository = $this->createStub( ThemeRepository::class );
		$repository->method( 'all_booster_themes' )->willReturn( $this->managed_themes );
		$repository->method( 'unavailable_managed_adoption_records' )->willReturn( $this->unavailable_themes );

		return $repository;
	}

	private function plugin( string $slug = 'example', string $provider = 'gh' ): Plugin {
		$plugin = Plugin::from_wp_array(
			$slug . '/' . $slug . '.php',
			array(
				'Name'    => ucfirst( $slug ),
				'Version' => '1.0.0',
			)
		);
		$this->configure_managed_package( $plugin, $slug, $provider );

		return $plugin;
	}

	private function theme( string $slug ): Theme {
		$GLOBALS['ran_booster_wp_theme_stub_data'][ $slug ] = array(
			'template' => $slug,
			'headers'  => array(
				'Name'    => ucfirst( $slug ),
				'Version' => '1.0.0',
			),
			'exists'   => true,
			'errors'   => false,
		);
		$theme = Theme::from_wp_theme_object( new \WP_Theme( $slug ) );
		$this->configure_managed_package( $theme, $slug, 'gh' );

		return $theme;
	}

	private function configure_managed_package( Plugin|Theme $package, string $slug, string $provider ): void {
		$package->set_repository( new ManagedRepository( $provider, 'owner/' . $slug, 'R_' . $slug, 'main', true, 'profile_123' ) );
		$package->set_adoption_token( AdoptionIdentity::create( $provider, 'R_' . $slug ) );
		$package->set_deployment_policy( DeploymentPolicy::AUTOMATIC );
	}

	private function activity_row( int $id, string $correlation_seed, string $type, Plugin|Theme $package, string $status, ?string $outcome, string $source, ?string $deployment_state = null ): object {
		return $this->raw_activity_row( $id, $correlation_seed, $type, (string) $package->get_identifier(), (string) $package->get_slug(), (string) ( $package->get_provider_code() ?? 'gh' ), (string) AdoptionIdentity::of( $package ), $status, $outcome, $source, $deployment_state );
	}

	private function raw_activity_row( int $id, string $correlation_seed, string $type, string $identifier, string $slug, string $provider, string $token, string $status, ?string $outcome, string $source, ?string $state = null, ?string $stage = null, ?string $completed_at = null ): object {
		$resolved_state = $state ?? ( 'succeeded' === $status ? 'succeeded' : 'failed' );
		$timestamp      = sprintf( '2026-07-23 12:%02d:30', $id );

		return (object) array(
			'id'               => $id,
			'correlation'      => substr( hash( 'sha256', $correlation_seed ), 0, 32 ),
			'sort_at'          => $timestamp,
			'started_at'       => sprintf( '2026-07-23 12:%02d:00', $id ),
			'completed_at'     => $completed_at ?? ( 'running' === $resolved_state || 'needs_attention' === $resolved_state ? null : $timestamp ),
			'provider'         => $provider,
			'subject_type'     => $type,
			'subject_identity' => $identifier,
			'adoption_token'   => $token,
			'context'          => '',
			'context_key'      => hash( 'sha256', $type . "\0" . $identifier . "\0" . $token . "\0" ),
			'operation'        => 'update',
			'purpose'          => null,
			'provenance'       => 'core',
			'actor'            => 0,
			'status'           => $status,
			'stage'            => $stage ?? ( 'running' === $resolved_state ? 'deployment.running' : 'completed' ),
			'reason'           => $outcome ?? '',
			'message'          => '',
			'remediation'      => '',
			'facts'            => (string) \RAN\Admin\wp_json_encode(
				array(
					'deployment_attempt_id'   => $id,
					'deployment_package_slug' => $slug,
					'deployment_source'       => $source,
					'deployment_state'        => $resolved_state,
					'deployment_outcome'      => $outcome,
					'deployment_resolved_at'  => null,
				)
			),
			'effect'           => 'none',
		);
	}

	/** @return array<string, mixed> */
	private function row( int $id, string $correlation_seed, string $slug, string $source, string $outcome, string $package_type = 'plugin' ): array {
		$request = new DeploymentRequest( 'owner/' . $slug, 'profile_123', true, 'main', $slug, null, DeploymentPolicy::AUTOMATIC, null );

		return array(
			'id'                      => $id,
			'correlation_id'          => substr( hash( 'sha256', $correlation_seed ), 0, 32 ),
			'source'                  => $source,
			'operation'               => 'update',
			'package_type'            => $package_type,
			'package_slug'            => $slug,
			'package_source'          => 'branch',
			'package_source_revision' => 1,
			'release_identity'        => null,
			'provider'                => 'gh',
			'provider_repository_id'  => 'R_' . $slug,
			'requested_ref'           => 'main',
			'resolved_ref'            => null,
			'delivery_id'             => 'webhook' === $source ? 'delivery-' . $id : null,
			'delivery_digest'         => 'webhook' === $source ? str_repeat( dechex( $id % 15 ), 64 ) : null,
			'state'                   => DeploymentOutcome::from_code( $outcome )->get_state()->value,
			'mutation_started_at'     => null,
			'outcome_code'            => $outcome,
			'request_json'            => $request->to_json(),
			'created_at'              => sprintf( '2026-07-23 12:%02d:00', $id ),
			'finished_at'             => sprintf( '2026-07-23 12:%02d:30', $id ),
		);
	}
}
