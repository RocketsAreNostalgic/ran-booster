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
use RAN\Theme;

final class BackgroundDeploymentFailureTest extends TestCase {
	use \RAN\Tests\Support\CapturesBoosterLog;

	private ActivityConnection $activity_db;
	/** @var array<string, Plugin> */
	private array $managed_plugins = array();
	/** @var array<string, Theme> */
	private array $managed_themes = array();
	/** @var list<array{identifier:string,slug:string,provider:string,credential_id:?string,adoption_token:string}> */
	private array $unavailable_plugins = array();
	/** @var list<array{identifier:string,slug:string,provider:string,credential_id:?string,adoption_token:string}> */
	private array $unavailable_themes = array();

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		parent::setUp();

		$this->activity_db                       = new ActivityConnection();
		$this->managed_plugins                   = array();
		$this->managed_themes                    = array();
		$this->unavailable_plugins               = array();
		$this->unavailable_themes                = array();
		$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );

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
		unset(
			$GLOBALS['ran_booster_background_failure_email_filter'],
			$GLOBALS['ran_booster_background_failure_filter_context'],
			$GLOBALS['ran_booster_general_preference_raw'],
			$GLOBALS['ran_booster_general_preference_cached_option'],
			$GLOBALS['ran_booster_general_preference_reads']
		);
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
		$this->stop_log_capture();
		unset(
			$GLOBALS['ran_booster_package_mutation_guard_file_mods'],
			$GLOBALS['ran_booster_package_mutation_guard_contexts'],
			$_POST['state'],
			$GLOBALS['ran_booster_activity_options'],
			$GLOBALS['ran_booster_repository_admin_allowed'],
			$GLOBALS['ran_booster_repository_admin_capabilities'],
			$GLOBALS['ran_booster_repository_admin_nonce_valid'],
			$GLOBALS['ran_booster_repository_admin_user_id'],
			$GLOBALS['ran_booster_repository_admin_user_meta'],
			$GLOBALS['ran_booster_repository_admin_user_meta_write_fails'],
			$GLOBALS['ran_booster_background_failure_actions'],
			$GLOBALS['ran_booster_background_failure_site_options'],
			$GLOBALS['ran_booster_background_failure_options'],
			$GLOBALS['ran_booster_background_failure_mail'],
			$GLOBALS['ran_booster_background_failure_mail_result'],
			$GLOBALS['ran_booster_background_failure_doing_cron'],
			$GLOBALS['ran_booster_background_failure_email_filter'],
			$GLOBALS['ran_booster_background_failure_filter_context'],
			$GLOBALS['ran_booster_general_preference_raw'],
			$GLOBALS['ran_booster_general_preference_cached_option'],
			$GLOBALS['ran_booster_general_preference_reads']
		);

		parent::tearDown();
	}

	public function test_monitor_reads_shared_deciding_outcomes_across_manual_webhook_and_stuck_runs(): void {
		$cleared   = $this->plugin( 'example' );
		$manual    = $this->plugin( 'manual-only' );
		$affected  = $this->plugin( 'affected' );
		$stuck     = $this->plugin( 'stuck-plugin' );
		$uncertain = $this->theme( 'uncertain' );
		$resolved  = $this->plugin( 'resolved' );

		$this->managed_plugins = array(
			(string) $cleared->get_identifier()  => $cleared,
			(string) $manual->get_identifier()   => $manual,
			(string) $affected->get_identifier() => $affected,
			(string) $stuck->get_identifier()    => $stuck,
			(string) $resolved->get_identifier() => $resolved,
		);
		$this->managed_themes  = array(
			(string) $uncertain->get_identifier() => $uncertain,
		);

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
		self::assertSame( 'running', $failures[0]['state'] );
		self::assertNull( $failures[0]['outcome_code'] );
		self::assertNull( $failures[0]['credential_id'] );
		self::assertSame( 'needs_attention', $failures[1]['state'] );
		self::assertSame( 'profile_123', $failures[2]['credential_id'] );
		self::assertSame( 'failed', $failures[3]['state'] );
		self::assertNull( $monitor->for_package( 'plugin', 'example' ) );
		self::assertNull( $monitor->for_package( 'plugin', 'resolved' ) );
		self::assertSame( 'affected', $monitor->for_package( package_type: 'plugin', package_slug: 'affected' )['package_slug'] ?? null );
		self::assertSame( 'manual-only', $monitor->for_package( package_type: 'plugin', package_slug: 'manual-only' )['package_slug'] ?? null );
		self::assertSame( 'stuck-plugin', $monitor->for_package( package_type: 'plugin', package_slug: 'stuck-plugin' )['package_slug'] ?? null );
		self::assertNotNull( $monitor->fingerprint() );
	}

	public function test_refusals_raise_no_notice_and_send_no_email(): void {
		$plugin                          = $this->plugin( 'example' );
		$this->managed_plugins           = array( (string) $plugin->get_identifier() => $plugin );
		$this->activity_db->read_results = array( array() );
		$monitor                         = $this->monitor();

		self::assertSame( array(), $monitor->failures() );
		self::assertNull( $monitor->for_package( 'plugin', 'example' ) );
		self::assertNull( $monitor->fingerprint(), 'No fingerprint means no notice and nothing to dismiss.' );

		$refusals = array(
			DeploymentOutcome::CODE_LOCK_UNAVAILABLE,
			DeploymentOutcome::CODE_POLICY_BLOCKED,
			DeploymentOutcome::CODE_PROVIDER_RATE_LIMITED,
			DeploymentOutcome::CODE_PROVIDER_SELECTION_CHANGED,
			DeploymentOutcome::CODE_SOURCE_PAUSED,
			DeploymentOutcome::CODE_STALE_EVENT,
		);
		$email    = new BackgroundDeploymentFailureEmail();
		foreach ( $refusals as $index => $code ) {
			self::assertFalse(
				$email->notify( DeploymentAttempt::from_database( $this->row( $index + 1, 'refusal-' . $code, 'example', 'webhook', $code ) ) ),
				'Refusal code ' . $code . ' must not send an email.'
			);
		}
		self::assertCount( 0, $GLOBALS['ran_booster_background_failure_mail'] );
	}

	public function test_notice_is_administrator_only_escaped_request_deduplicated_and_dismissible_per_user(): void {
		$plugin                          = $this->plugin( 'affected' );
		$this->managed_plugins           = array( (string) $plugin->get_identifier() => $plugin );
		$this->activity_db->read_results = array(
			array( $this->activity_row( 1, 'affected', 'plugin', $plugin, 'failed', DeploymentOutcome::CODE_PROVIDER_CREDENTIAL_REJECTED, 'webhook' ) ),
		);
		$monitor                         = $this->monitor();
		$notice                          = new DeploymentAdminPresenter( $monitor );

		self::assertTrue( $notice->should_render() );
		$this->activity_db->read_results = array();

		ob_start();
		$notice->render();
		$notice->render();
		$html = (string) ob_get_clean();

		self::assertSame( 1, substr_count( $html, 'data-ran-booster-background-failure-notice' ) );
		self::assertStringContainsString( '<div class="ran-wp-ui-text is-heading-md ran-wp-ui-notice__title">RAN Booster update failed</div>', $html );
		self::assertStringContainsString( '<div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content>', $html );
		self::assertStringContainsString( '<div class="ran-wp-ui-notice__actions" data-ran-booster-ui-notice-actions>', $html );
		self::assertStringContainsString( 'class="' . \RAN\Admin\Component\ButtonClasses::for( 'neutral', 'solid', true, true ) . ' ran-wp-ui-notice__action-button" href="', $html );
		self::assertStringContainsString( 'class="' . \RAN\Admin\Component\ButtonClasses::for( 'neutral', 'outline', true, true ) . ' ran-wp-ui-notice__action-button" href="', $html );
		self::assertStringContainsString( 'tab=troubleshooting&amp;panel=activity', $html );
		self::assertStringContainsString( 'tab=gh&amp;view=credentials&amp;replace_credential=profile_123', $html );
		self::assertStringNotContainsString( 'secret-canary', $html );

		self::assertMatchesRegularExpression( '/data-ran-booster-notice-state="([^"]+)"/', $html );
		preg_match( '/data-ran-booster-notice-state="([^"]+)"/', $html, $matches );
		if ( ! isset( $matches[1] ) ) {
			self::fail( 'The rendered notice did not include its state nonce.' );
		}
		$_POST['state'] = $matches[1];
		self::assertStringContainsString( '<button type="button" class="notice-dismiss" hidden style="display:none"><span class="screen-reader-text">Dismiss this notice.</span></button>', $html );
		self::assertStringNotContainsString( 'Acknowledge this incident', $html );
		self::assertStringNotContainsString( 'class="button', $html );
		self::assertSame( 0, substr_count( $html, 'hide-if-no-js' ) );
		$result = ( new DeploymentAdminController( $this->createStub( Dashboard::class ), monitor: $monitor ) )->handle();

		self::assertTrue( $result['success'] );
		self::assertFalse( ( new DeploymentAdminPresenter( $monitor ) )->should_render() );
		$GLOBALS['ran_booster_repository_admin_user_id'] = 18;
		self::assertTrue( ( new DeploymentAdminPresenter( $monitor ) )->should_render() );

		$GLOBALS['ran_booster_repository_admin_capabilities']['manage_options'] = false;
		ob_start();
		( new DeploymentAdminPresenter( $monitor ) )->render();
		self::assertSame( '', (string) ob_get_clean() );
	}

	public function test_stuck_running_run_renders_still_running_copy_in_notice_and_plugin_row_without_credential_link(): void {
		$plugin                          = $this->plugin( 'example' );
		$this->managed_plugins           = array( (string) $plugin->get_identifier() => $plugin );
		$this->activity_db->read_results = array(
			array( $this->activity_row( 4, 'stuck', 'plugin', $plugin, 'incomplete', null, 'webhook', deployment_state: 'running' ) ),
		);
		$monitor                         = $this->monitor();

		ob_start();
		( new DeploymentAdminPresenter( $monitor ) )->render();
		$notice_html = (string) ob_get_clean();

		self::assertStringContainsString( 'RAN Booster update failed', $notice_html );
		self::assertStringContainsString( 'Still running. Review it in Activity.', $notice_html );
		self::assertStringContainsString( 'Review deployment</a>', $notice_html );
		self::assertStringNotContainsString( 'Replace credential</a>', $notice_html );

		$rows = new ManagedPluginFailureRows( $this->plugin_repository(), $monitor );
		$rows->register();
		$registrations = $GLOBALS['ran_booster_background_failure_actions']['after_plugin_row_example/example.php'] ?? array();
		self::assertCount( 1, $registrations );
		ob_start();
		$registrations[0]['callback']( 'example/example.php' );
		$row_html = (string) ob_get_clean();

		self::assertStringContainsString( 'RAN Booster update failed', $row_html );
		self::assertStringContainsString( 'Still running. Review it in <a href="https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=troubleshooting&amp;panel=activity&amp;attempt=4&amp;reference=', $row_html );
		self::assertStringContainsString( '>Activity</a>.', $row_html );
		self::assertStringNotContainsString( 'Review deployment</a>', $row_html );
		self::assertStringNotContainsString( 'Replace credential</a>', $row_html );

		$GLOBALS['ran_booster_repository_admin_capabilities']['manage_options'] = false;
		ob_start();
		$registrations[0]['callback']( 'example/example.php' );
		$unauthorized_row_html = (string) ob_get_clean();
		self::assertStringContainsString( 'Still running. Review it in Activity.', $unauthorized_row_html );
		self::assertStringNotContainsString( '<a ', $unauthorized_row_html );
	}

	public function test_file_mods_disabled_keeps_the_failure_notice_deployment_link(): void {
		$plugin                          = $this->plugin( 'example' );
		$this->managed_plugins           = array( (string) $plugin->get_identifier() => $plugin );
		$this->activity_db->read_results = array(
			array( $this->activity_row( 1, 'affected', 'plugin', $plugin, 'failed', DeploymentOutcome::CODE_PROVIDER_CREDENTIAL_REJECTED, 'webhook' ) ),
		);
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = false;
		ob_start();
		( new DeploymentAdminPresenter( $this->monitor() ) )->render();
		$html = (string) ob_get_clean();

		self::assertStringContainsString( 'Review deployment</a>', $html );
		self::assertStringNotContainsString( 'replace_credential=', $html );
		self::assertStringNotContainsString( 'Replace credential</a>', $html );
	}

	public function test_stale_incident_state_cannot_acknowledge_a_new_failure(): void {
		$first                           = $this->plugin( 'first' );
		$second                          = $this->plugin( 'second' );
		$this->managed_plugins           = array(
			(string) $first->get_identifier()  => $first,
			(string) $second->get_identifier() => $second,
		);
		$first_row                       = $this->activity_row( 1, 'first', 'plugin', $first, 'failed', DeploymentOutcome::CODE_PROVIDER_CREDENTIAL_REJECTED, 'webhook' );
		$second_row                      = $this->activity_row( 2, 'second', 'plugin', $second, 'failed', DeploymentOutcome::CODE_PROVIDER_CREDENTIAL_REJECTED, 'webhook' );
		$this->activity_db->read_results = array( array( $first_row ) );
		$fingerprint                     = $this->monitor()->fingerprint();
		$_POST['state']                  = \wp_create_nonce( DeploymentAdminController::NONCE_ACTION . ':' . $fingerprint );
		$this->activity_db->read_results = array( array( $second_row, $first_row ) );
		$result                          = ( new DeploymentAdminController( $this->createStub( Dashboard::class ), monitor: $this->monitor() ) )->handle();
		self::assertSame( 409, $result['status'] );
		self::assertSame( array(), $GLOBALS['ran_booster_repository_admin_user_meta'] );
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

	public function test_dismissal_rejects_unauthorized_invalid_nonce_and_persistence_failure(): void {
		$plugin                          = $this->plugin( 'affected' );
		$this->managed_plugins           = array( (string) $plugin->get_identifier() => $plugin );
		$this->activity_db->read_results = array(
			array( $this->activity_row( 1, 'affected', 'plugin', $plugin, 'failed', DeploymentOutcome::CODE_PROVIDER_CREDENTIAL_REJECTED, 'webhook' ) ),
		);
		$monitor                         = $this->monitor();
		$controller                      = new DeploymentAdminController( $this->createStub( Dashboard::class ), monitor: $monitor );
		$_POST['state']                  = \wp_create_nonce( DeploymentAdminController::NONCE_ACTION . ':' . $monitor->fingerprint() );

		$GLOBALS['ran_booster_repository_admin_capabilities']['manage_options'] = false;
		self::assertSame( 403, $controller->handle()['status'] );
		$GLOBALS['ran_booster_repository_admin_capabilities']['manage_options'] = true;
		$GLOBALS['ran_booster_repository_admin_nonce_valid']                    = false;
		self::assertThat( $controller->handle()['status'], self::identicalTo( 403 ) );
		$GLOBALS['ran_booster_repository_admin_nonce_valid']           = true;
		$GLOBALS['ran_booster_repository_admin_user_meta_write_fails'] = true;
		self::assertSame( 500, $controller->handle()['status'] );
	}

	public function test_plugin_screen_registers_and_renders_aword_press_native_failure_row(): void {
		$plugin                          = $this->plugin( 'example' );
		$this->managed_plugins           = array( (string) $plugin->get_identifier() => $plugin );
		$this->activity_db->read_results = array(
			array( $this->activity_row( 1, 'affected', 'plugin', $plugin, 'failed', DeploymentOutcome::CODE_PROVIDER_CREDENTIAL_REJECTED, 'webhook' ) ),
		);
		$rows                            = new ManagedPluginFailureRows( $this->plugin_repository(), $this->monitor() );

		$rows->register();

		$registrations = $GLOBALS['ran_booster_background_failure_actions']['after_plugin_row_example/example.php'] ?? array();
		self::assertCount( 1, $registrations );
		ob_start();
		$registrations[0]['callback']( 'example/example.php' );
		$html = (string) ob_get_clean();

		self::assertStringContainsString( 'plugin-update-tr', $html );
		self::assertStringContainsString( 'notice-error', $html );
		self::assertStringContainsString( 'class="notice notice-error update-message inline notice-alt"', $html );
		self::assertStringNotContainsString( 'data-ran-booster-ui-notice', $html );
		self::assertStringContainsString( 'RAN Booster update failed', $html );
		self::assertStringContainsString( 'Git provider rejected', $html );
		self::assertStringContainsString( 'Replace credential', $html );
		self::assertStringContainsString( 'tab=gh&amp;view=credentials&amp;replace_credential=profile_123', $html );
		self::assertSame( 1, substr_count( $html, '<a ' ) );
		self::assertStringNotContainsString( 'Review deployment</a>', $html );

		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = false;
		ob_start();
		$registrations[0]['callback']( 'example/example.php' );
		$locked = (string) ob_get_clean();

		self::assertStringContainsString( 'Review deployment</a>', $locked );
		self::assertSame( 1, substr_count( $locked, '<a ' ) );
		self::assertStringNotContainsString( 'replace_credential=', $locked );
		self::assertStringNotContainsString( 'Replace credential</a>', $locked );

		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = true;

		$render_outcome = function ( string $code, bool $manage_options = true ): string {
			$GLOBALS['ran_booster_repository_admin_capabilities'] = array(
				'manage_options'   => $manage_options,
				'update_plugins'   => true,
				'activate_plugins' => $manage_options,
			);
			$GLOBALS['ran_booster_background_failure_actions']    = array();

			$plugin                          = $this->plugin( 'example' );
			$this->managed_plugins           = array( (string) $plugin->get_identifier() => $plugin );
			$this->activity_db->read_results = array( array( $this->activity_row( 2, 'row-' . $code, 'plugin', $plugin, 'failed', $code, 'webhook' ) ) );
			( new ManagedPluginFailureRows( $this->plugin_repository(), $this->monitor() ) )->register();
			$hooks = $GLOBALS['ran_booster_background_failure_actions']['after_plugin_row_example/example.php'] ?? array();
			self::assertCount( 1, $hooks );
			ob_start();
			$hooks[0]['callback']( 'example/example.php' );
			return (string) ob_get_clean();
		};

		$linked_explanation = $render_outcome( DeploymentOutcome::CODE_ARCHIVE_COMPRESSED_TOO_LARGE );
		self::assertStringContainsString( 'Download limits in Booster Settings</a>', $linked_explanation );
		self::assertSame( 1, substr_count( $linked_explanation, '<a ' ) );
		self::assertStringNotContainsString( 'Review deployment</a>', $linked_explanation );
		self::assertStringNotContainsString( 'Replace credential</a>', $linked_explanation );

		foreach ( array( DeploymentOutcome::CODE_UPGRADER_FAILED, DeploymentOutcome::CODE_PROVIDER_REQUEST_INVALID, DeploymentOutcome::CODE_PROVIDER_REPOSITORY_MISSING ) as $activity_fallback_code ) {
			$unlinked_explanation = $render_outcome( $activity_fallback_code );
			self::assertStringContainsString( 'Review deployment</a>', $unlinked_explanation, $activity_fallback_code );
			self::assertSame( 1, substr_count( $unlinked_explanation, '<a ' ), $activity_fallback_code );
			self::assertStringNotContainsString( 'Replace credential</a>', $unlinked_explanation, $activity_fallback_code );
		}

		$restricted = $render_outcome( DeploymentOutcome::CODE_PROVIDER_CREDENTIAL_REJECTED, false );
		self::assertStringContainsString( 'Git provider rejected', $restricted );
		self::assertStringNotContainsString( '<a ', $restricted );

		// Deactivated non-GitHub provider: fall through to attempt-specific Activity instead of Overview.
		$deactivated_links                                    = new ProviderTabLinks( static fn (): AdminTabRegistry => new AdminTabRegistry( new ProviderRegistry() ) );
		$GLOBALS['ran_booster_repository_admin_capabilities'] = array(
			'manage_options'   => true,
			'update_plugins'   => true,
			'activate_plugins' => true,
		);
		$GLOBALS['ran_booster_background_failure_actions']    = array();

		$bb_plugin                       = $this->plugin( 'bb-plugin', 'bb' );
		$this->managed_plugins           = array( (string) $bb_plugin->get_identifier() => $bb_plugin );
		$this->activity_db->read_results = array( array( $this->activity_row( 3, 'bb-rejected', 'plugin', $bb_plugin, 'failed', DeploymentOutcome::CODE_PROVIDER_CREDENTIAL_REJECTED, 'webhook' ) ) );
		( new ManagedPluginFailureRows( $this->plugin_repository(), $this->monitor(), $deactivated_links ) )->register();
		$bb_hooks = $GLOBALS['ran_booster_background_failure_actions']['after_plugin_row_bb-plugin/bb-plugin.php'] ?? array();
		self::assertCount( 1, $bb_hooks );
		ob_start();
		$bb_hooks[0]['callback']( 'bb-plugin/bb-plugin.php' );
		$deactivated_row = (string) ob_get_clean();
		self::assertStringContainsString( 'Review deployment</a>', $deactivated_row );
		self::assertStringContainsString( 'tab=troubleshooting&amp;panel=activity&amp;attempt=3&amp;reference=', $deactivated_row );
		self::assertSame( 1, substr_count( $deactivated_row, '<a ' ) );
		self::assertStringNotContainsString( 'Replace credential</a>', $deactivated_row );
		self::assertStringNotContainsString( 'tab=overview', $deactivated_row );

		$GLOBALS['ran_booster_repository_admin_capabilities']['manage_options'] = false;
		ob_start();
		$bb_hooks[0]['callback']( 'bb-plugin/bb-plugin.php' );
		$deactivated_restricted = (string) ob_get_clean();
		self::assertStringNotContainsString( '<a ', $deactivated_restricted );
	}

	public function test_email_sends_for_unattended_webhook_and_bulk_runs_with_neutral_copy_and_respects_toggle(): void {
		$email   = new BackgroundDeploymentFailureEmail( new GeneralPreferenceStore() );
		$webhook = DeploymentAttempt::from_database(
			$this->row( 1, 'affected', 'example', 'webhook', DeploymentOutcome::CODE_PROVIDER_CREDENTIAL_REJECTED )
		);

		self::assertTrue( $email->notify( $webhook ) );
		self::assertCount( 1, $GLOBALS['ran_booster_background_failure_mail'] );
		$sent = $GLOBALS['ran_booster_background_failure_mail'][0];
		self::assertSame( 'admin@example.test', $sent['to'] );
		self::assertSame( '[Example & Site] A RAN Booster update failed', $sent['subject'] );
		self::assertStringContainsString( 'RAN Booster could not deploy example (plugin) from GH.', $sent['message'] );
		self::assertStringContainsString( 'Git provider rejected', $sent['message'] );
		self::assertStringContainsString( 'Activity ID:', $sent['message'] );
		self::assertStringContainsString( 'Review deployment activity:', $sent['message'] );
		self::assertStringNotContainsString( 'profile_123', $sent['message'] );
		self::assertStringNotContainsString( 'secret-canary', $sent['message'] );

		// Interactive single manual Reinstall sends no email.
		$manual = DeploymentAttempt::from_database(
			$this->row( 2, 'manual-failure', 'example', 'manual', DeploymentOutcome::CODE_PROVIDER_CREDENTIAL_REJECTED )
		);
		self::assertFalse( $email->notify( $manual ) );
		self::assertCount( 1, $GLOBALS['ran_booster_background_failure_mail'] );

		// Unattended cron bulk Reinstall sends one email with the same neutral copy.
		$GLOBALS['ran_booster_background_failure_doing_cron'] = true;
		self::assertTrue( $email->notify( $manual ) );
		self::assertCount( 2, $GLOBALS['ran_booster_background_failure_mail'] );
		self::assertSame( '[Example & Site] A RAN Booster update failed', $GLOBALS['ran_booster_background_failure_mail'][1]['subject'] );

		// Succeeded and non-terminal (running) attempts send no email.
		$success                 = DeploymentAttempt::from_database(
			$this->row( 3, 'success', 'example', 'webhook', DeploymentOutcome::CODE_DEPLOYED )
		);
		$running                 = $this->row( 4, 'stuck', 'example', 'webhook', DeploymentOutcome::CODE_PROVIDER_CREDENTIAL_REJECTED );
		$running['state']        = 'running';
		$running['outcome_code'] = null;
		$running['finished_at']  = null;
		self::assertFalse( $email->notify( $success ) );
		self::assertFalse( $email->notify( DeploymentAttempt::from_database( $running ) ) );
		self::assertCount( 2, $GLOBALS['ran_booster_background_failure_mail'] );

		// Turning deployment failure emails Off in General Settings suppresses email while leaving notices active.
		$GLOBALS['ran_booster_general_preference_raw'] = \RAN\Settings\maybe_serialize(
			array( 'deployment_failure_emails' => false )
		);
		unset( $GLOBALS['ran_booster_general_preference_cached_option'] );
		self::assertFalse( $email->notify( $webhook ) );
		self::assertFalse( $email->notify( $manual ) );
		self::assertCount( 2, $GLOBALS['ran_booster_background_failure_mail'] );

		$plugin                          = $this->plugin( 'example' );
		$this->managed_plugins           = array( (string) $plugin->get_identifier() => $plugin );
		$this->activity_db->read_results = array(
			array( $this->activity_row( 1, 'affected', 'plugin', $plugin, 'failed', DeploymentOutcome::CODE_PROVIDER_CREDENTIAL_REJECTED, 'webhook' ) ),
		);
		self::assertTrue( ( new DeploymentAdminPresenter( $this->monitor() ) )->should_render() );
	}

	/** @return array<string,array{mixed,bool,bool}> */
	public static function failure_email_constant_cases(): array {
		return array(
			'false constant overrides saved on' => array( false, true, false ),
			'true constant overrides saved off' => array( true, false, true ),
			'invalid string falls back to on'   => array( 'no', false, true ),
			'invalid integer falls back to on'  => array( 0, false, true ),
		);
	}

	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	#[\PHPUnit\Framework\Attributes\DataProvider( 'failure_email_constant_cases' )]
	public function test_failure_email_constant_controls_notification_delivery( mixed $constant_value, bool $saved_value, bool $expected_sent ): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		define( 'RAN_BOOSTER_DEPLOYMENT_FAILURE_EMAILS', $constant_value );
		$GLOBALS['ran_booster_general_preference_raw'] = \RAN\Settings\maybe_serialize(
			array( 'deployment_failure_emails' => $saved_value )
		);
		unset( $GLOBALS['ran_booster_general_preference_cached_option'] );

		$attempt = DeploymentAttempt::from_database(
			$this->row( 1, 'constant-override', 'example', 'webhook', DeploymentOutcome::CODE_PROVIDER_CREDENTIAL_REJECTED )
		);

		self::assertSame( $expected_sent, ( new BackgroundDeploymentFailureEmail() )->notify( $attempt ) );
		self::assertCount( $expected_sent ? 1 : 0, $GLOBALS['ran_booster_background_failure_mail'] );
	}

	public function test_email_filter_receives_no_source_code_even_from_an_extended_row(): void {
		$previous = $GLOBALS['ran_booster_background_failure_email_filter'] ?? null;
		try {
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
				self::assertSame( 'example', $inputs[1]['package_slug'] );
				self::assertSame( 'provider_request_invalid', $inputs[1]['outcome_code'] );
				foreach ( array( $inputs[0], $inputs[1], $GLOBALS['ran_booster_background_failure_mail'] ) as $sink ) {
					$export = \RAN\Admin\wp_json_encode( $sink );
					self::assertIsString( $export );
					self::assertStringNotContainsString( 'source_code', $export );
					self::assertStringNotContainsString( $sentinel, $export );
				}
			}
		} finally {
			if ( null === $previous ) {
				unset( $GLOBALS['ran_booster_background_failure_email_filter'] );
			} else {
				$GLOBALS['ran_booster_background_failure_email_filter'] = $previous;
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
				(object) array(
					'id'               => 12,
					'correlation'      => substr( hash( 'sha256', 'missing-disk' ), 0, 32 ),
					'sort_at'          => '2026-07-23 12:12:30',
					'started_at'       => '2026-07-23 12:12:00',
					'completed_at'     => '2026-07-23 12:12:30',
					'provider'         => 'gh',
					'subject_type'     => 'plugin',
					'subject_identity' => 'missing-plugin/missing-plugin.php',
					'adoption_token'   => $token,
					'context'          => '',
					'context_key'      => hash( 'sha256', "plugin\0missing-plugin/missing-plugin.php\0{$token}\0" ),
					'operation'        => 'update',
					'purpose'          => null,
					'provenance'       => 'core',
					'actor'            => 0,
					'status'           => 'incomplete',
					'stage'            => 'deployment.needs_attention',
					'reason'           => DeploymentOutcome::CODE_RESTORATION_UNCERTAIN,
					'message'          => '',
					'remediation'      => '',
					'facts'            => (string) \RAN\Admin\wp_json_encode(
						array(
							'deployment_attempt_id'   => 12,
							'deployment_package_slug' => 'missing-plugin',
							'deployment_source'       => 'webhook',
							'deployment_state'        => 'needs_attention',
							'deployment_outcome'      => DeploymentOutcome::CODE_RESTORATION_UNCERTAIN,
							'deployment_resolved_at'  => null,
						)
					),
					'effect'           => 'none',
				),
			),
		);

		$monitor  = $this->monitor();
		$failures = $monitor->failures();

		self::assertFalse( $monitor->unavailable() );
		self::assertCount( 1, $failures );
		self::assertSame( 'missing-plugin', $failures[0]['package_slug'] );
		self::assertSame( 'needs_attention', $failures[0]['state'] );
		self::assertSame( 'profile_missing', $failures[0]['credential_id'] );

		$presenter = new DeploymentAdminPresenter( $monitor );
		self::assertTrue( $presenter->should_render() );
		ob_start();
		$presenter->render();
		$html = (string) ob_get_clean();

		self::assertStringContainsString( 'RAN Booster update failed', $html );
		self::assertStringContainsString( 'missing-plugin', $html );
		self::assertStringContainsString( 'Review deployment', $html );
	}

	public function test_monitor_preserves_unavailable_activity_signal_and_logs_bounded_diagnostic(): void {
		$plugin                          = $this->plugin( 'example' );
		$this->managed_plugins           = array( (string) $plugin->get_identifier() => $plugin );
		$this->activity_db->read_results = array( array() );

		$verified_empty = $this->monitor();
		self::assertSame( array(), $verified_empty->failures() );
		self::assertFalse( $verified_empty->unavailable() );

		$this->start_log_capture();
		$this->activity_db->read_results = array( false );
		$unavailable                     = $this->monitor();

		self::assertSame( array(), $unavailable->failures() );
		self::assertTrue( $unavailable->unavailable() );
		self::assertNull( $unavailable->fingerprint() );
		self::assertSame( array(), $unavailable->failures(), 'Cached unavailable status must not re-log in the same request.' );

		$lines = $this->captured_log_lines();
		self::assertCount( 1, $lines );
		self::assertStringContainsString( 'background deployment failure status unavailable', $lines[0] );
		self::assertStringContainsString( '"step":"background_failure_status"', $lines[0] );
		self::assertStringContainsString( '"outcome_code":"activity_unavailable"', $lines[0] );
	}

	private function monitor(): BackgroundDeploymentFailureMonitor {
		return new BackgroundDeploymentFailureMonitor(
			new ActivityStore( $this->activity_db ),
			$this->plugin_repository(),
			$this->theme_repository(),
			new ProviderRegistry()
		);
	}

	private function plugin_repository(): PluginRepository {
		$plugins     = $this->managed_plugins;
		$unavailable = $this->unavailable_plugins;
		return new class( $plugins, $unavailable ) extends PluginRepository {
			/**
			 * @param array<string, Plugin> $plugins
			 * @param list<array{identifier:string,slug:string,provider:string,credential_id:?string,adoption_token:string}> $unavailable
			 */
			public function __construct( private array $plugins, private array $unavailable ) {
			}

			/** @return array<string, Plugin> */
			public function all_booster_plugins(): array {
				return $this->plugins;
			}

			/** @return list<array{identifier:string,slug:string,provider:string,credential_id:?string,adoption_token:string}> */
			public function unavailable_managed_adoption_records(): array {
				return $this->unavailable;
			}
		};
	}

	private function theme_repository(): ThemeRepository {
		$themes      = $this->managed_themes;
		$unavailable = $this->unavailable_themes;
		return new class( $themes, $unavailable ) extends ThemeRepository {
			/**
			 * @param array<string, Theme> $themes
			 * @param list<array{identifier:string,slug:string,provider:string,credential_id:?string,adoption_token:string}> $unavailable
			 */
			public function __construct( private array $themes, private array $unavailable ) {
			}

			/** @return array<string, Theme> */
			public function all_booster_themes(): array {
				return $this->themes;
			}

			/** @return list<array{identifier:string,slug:string,provider:string,credential_id:?string,adoption_token:string}> */
			public function unavailable_managed_adoption_records(): array {
				return $this->unavailable;
			}
		};
	}

	private function plugin( string $slug = 'example', string $provider = 'gh' ): Plugin {
		$plugin = Plugin::from_wp_array(
			$slug . '/' . $slug . '.php',
			array(
				'Name'        => ucfirst( $slug ),
				'PluginURI'   => '',
				'Version'     => '1.0.0',
				'Description' => '',
				'Author'      => '',
				'AuthorURI'   => '',
				'TextDomain'  => '',
				'DomainPath'  => '',
				'Network'     => false,
				'Title'       => ucfirst( $slug ),
				'AuthorName'  => '',
			)
		);
		$plugin->set_repository( new ManagedRepository( $provider, 'owner/' . $slug, 'R_' . $slug, 'main', true, 'profile_123' ) );
		$plugin->set_adoption_token( AdoptionIdentity::create( $provider, 'R_' . $slug ) );
		$plugin->set_deployment_policy( DeploymentPolicy::AUTOMATIC );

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
		$theme->set_repository( new ManagedRepository( 'gh', 'owner/' . $slug, 'R_' . $slug, 'main', true, 'profile_123' ) );
		$theme->set_adoption_token( AdoptionIdentity::create( 'gh', 'R_' . $slug ) );
		$theme->set_deployment_policy( DeploymentPolicy::AUTOMATIC );

		return $theme;
	}

	private function activity_row(
		int $id,
		string $correlation_seed,
		string $type,
		Plugin|Theme $package,
		string $status,
		?string $outcome,
		string $source,
		?string $deployment_state = null
	): object {
		$identifier = (string) $package->get_identifier();
		$token      = (string) AdoptionIdentity::of( $package );
		$state      = $deployment_state ?? ( 'succeeded' === $status ? 'succeeded' : 'failed' );
		$timestamp  = sprintf( '2026-07-23 12:%02d:30', $id );

		return (object) array(
			'id'               => $id,
			'correlation'      => substr( hash( 'sha256', $correlation_seed ), 0, 32 ),
			'sort_at'          => $timestamp,
			'started_at'       => sprintf( '2026-07-23 12:%02d:00', $id ),
			'completed_at'     => 'running' === $state || 'needs_attention' === $state ? null : $timestamp,
			'provider'         => (string) ( $package->get_provider_code() ?? 'gh' ),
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
			'stage'            => 'running' === $state ? 'deployment.running' : 'completed',
			'reason'           => $outcome ?? '',
			'message'          => '',
			'remediation'      => '',
			'facts'            => (string) \RAN\Admin\wp_json_encode(
				array(
					'deployment_attempt_id'   => $id,
					'deployment_package_slug' => (string) $package->get_slug(),
					'deployment_source'       => $source,
					'deployment_state'        => $state,
					'deployment_outcome'      => $outcome,
					'deployment_resolved_at'  => null,
				)
			),
			'effect'           => 'none',
		);
	}

	/** @return array<string, mixed> */
	private function row(
		int $id,
		string $correlation_seed,
		string $slug,
		string $source,
		string $outcome,
		string $package_type = 'plugin'
	): array {
		$request = new DeploymentRequest(
			'owner/' . $slug,
			'profile_123',
			true,
			'main',
			$slug,
			null,
			DeploymentPolicy::AUTOMATIC,
			null
		);
		$state   = DeploymentOutcome::from_code( $outcome )->get_state()->value;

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
			'state'                   => $state,
			'mutation_started_at'     => null,
			'outcome_code'            => $outcome,
			'request_json'            => $request->to_json(),
			'created_at'              => sprintf( '2026-07-23 12:%02d:00', $id ),
			'finished_at'             => sprintf( '2026-07-23 12:%02d:30', $id ),
		);
	}
}
