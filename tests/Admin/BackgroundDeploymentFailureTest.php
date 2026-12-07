<?php

declare(strict_types=1);

namespace RAN\Tests\Admin;

require_once dirname( __DIR__ ) . '/Deployment/AttemptRepositoryDatabase.php';
require_once dirname( __DIR__ ) . '/Support/RepositoryAdminWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Deployment/PackageMutationGuardWordPressFunctions.php';
require_once __DIR__ . '/CredentialExpiryWordPressFunctions.php';
require_once __DIR__ . '/BackgroundDeploymentFailureWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Activity/ActivityConnection.php';
require_once dirname( __DIR__ ) . '/Activity/ActivityWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Support/NoticeIconGlobalWordPressFunctions.php';

use PHPUnit\Framework\TestCase;
use RAN\Admin\BackgroundDeploymentFailureEmail;
use RAN\Admin\BackgroundDeploymentFailureMonitor;
use RAN\Admin\DeploymentAdminController;
use RAN\Admin\DeploymentAdminPresenter;
use RAN\Admin\ManagedPluginFailureRows;
use RAN\Deployment\DeploymentAttempt;
use RAN\Deployment\DeploymentAttemptRepository;
use RAN\Deployment\DeploymentOutcome;
use RAN\Deployment\DeploymentPolicy;
use RAN\Dashboard;
use RAN\Deployment\DeploymentRequest;
use RAN\ManagedRepository;
use RAN\Plugin;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\Storage\Database;
use RAN\Storage\PluginRepository;
use RAN\Tests\Deployment\AttemptRepositoryDatabase;

final class BackgroundDeploymentFailureTest extends TestCase {
	private AttemptRepositoryDatabase $database;
	private DeploymentAttemptRepository $attempts;

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		parent::setUp();

		$this->database = new AttemptRepositoryDatabase();
		$this->attempts = new DeploymentAttemptRepository(
			$this->database,
			'wp_ran_booster_deployment_attempts',
			database_lifecycle: $this->createStub( Database::class )
		);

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
		unset(
			$GLOBALS['ran_booster_background_failure_email_filter'],
			$GLOBALS['ran_booster_background_failure_filter_context']
		);
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
		unset(
			$GLOBALS['ran_booster_package_mutation_guard_file_mods'],
			$GLOBALS['ran_booster_package_mutation_guard_contexts'],
			$_POST['state'],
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
			$GLOBALS['ran_booster_background_failure_email_filter'],
			$GLOBALS['ran_booster_background_failure_filter_context']
		);

		parent::tearDown();
	}

	public function test_monitor_reports_only_the_newest_current_webhook_failure_for_each_package(): void {
		$this->database->rows    = array(
			$this->row( 1, 'old-failure', 'example', 'webhook', DeploymentOutcome::CODE_PROVIDER_CREDENTIAL_REJECTED ),
			$this->row( 2, 'new-success', 'example', 'webhook', DeploymentOutcome::CODE_DEPLOYED ),
			$this->row( 3, 'manual-failure', 'manual-only', 'manual', DeploymentOutcome::CODE_PROVIDER_ACCESS_DENIED ),
			$this->row( 4, 'current-failure', 'affected', 'webhook', DeploymentOutcome::CODE_PROVIDER_CREDENTIAL_REJECTED ),
			$this->row( 5, 'uncertain', 'uncertain', 'webhook', DeploymentOutcome::CODE_INTERRUPTED, 'theme' ),
		);
		$resolved                = $this->row( 6, 'resolved', 'resolved', 'webhook', DeploymentOutcome::CODE_INTERRUPTED );
		$resolved['resolved_at'] = '2026-07-23 12:07:00';
		$resolved['resolved_by'] = 17;
		$this->database->rows[]  = $resolved;

		$monitor  = $this->monitor();
		$failures = $monitor->failures();

		self::assertSame( array( 'uncertain', 'affected' ), array_column( $failures, 'package_slug' ) );
		self::assertSame( 'needs_attention', $failures[0]['state'] );
		self::assertSame( 'profile_123', $failures[1]['credential_id'] );
		self::assertNull( $monitor->for_package( 'plugin', 'example' ) );
		self::assertSame( 'affected', $monitor->for_package( package_type: 'plugin', package_slug: 'affected' )['package_slug'] ?? null );
		self::assertNotNull( $monitor->fingerprint() );
	}

	public function test_a_run_the_pause_refused_is_no_background_failure_anywhere(): void {
		$this->database->rows = array(
			$this->row( 1, 'paused', 'example', 'webhook', DeploymentOutcome::CODE_SOURCE_PAUSED ),
		);
		$monitor              = $this->monitor();

		self::assertSame( array(), $monitor->failures() );
		self::assertNull( $monitor->for_package( 'plugin', 'example' ) );
		self::assertNull( $monitor->fingerprint(), 'No fingerprint means no notice and nothing to dismiss.' );

		self::assertFalse( ( new BackgroundDeploymentFailureEmail() )->notify( DeploymentAttempt::from_database( $this->database->rows[0] ) ) );
		self::assertCount( 0, $GLOBALS['ran_booster_background_failure_mail'] );
	}

	public function test_notice_is_administrator_only_escaped_request_deduplicated_and_dismissible_per_user(): void {
		$this->database->rows = array(
			$this->row( 1, 'affected', 'affected', 'webhook', DeploymentOutcome::CODE_PROVIDER_CREDENTIAL_REJECTED ),
		);
		$monitor              = $this->monitor();
		$notice               = new DeploymentAdminPresenter( $monitor );

		self::assertTrue( $notice->should_render() );
		$this->database->rows = array();

		ob_start();
		$notice->render();
		$notice->render();
		$html = (string) ob_get_clean();

		self::assertSame( 1, substr_count( $html, 'data-ran-booster-background-failure-notice' ) );
		self::assertStringContainsString( '<div class="ran-wp-ui-text is-heading-md ran-wp-ui-notice__title">Booster automatic deployment failed</div>', $html );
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

	public function test_file_mods_disabled_keeps_the_failure_notice_deployment_link(): void {
		$this->database->rows                                    = array( $this->row( 1, 'affected', 'example', 'webhook', DeploymentOutcome::CODE_PROVIDER_CREDENTIAL_REJECTED ) );
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = false;
		ob_start();
		( new DeploymentAdminPresenter( $this->monitor() ) )->render();
		$html = (string) ob_get_clean();

		self::assertStringContainsString( 'Review deployment</a>', $html );
		self::assertStringNotContainsString( 'replace_credential=', $html );
		self::assertStringNotContainsString( 'Replace credential</a>', $html );
	}

	public function test_stale_incident_state_cannot_acknowledge_a_new_failure(): void {
		$this->database->rows   = array( $this->row( 1, 'first', 'first', 'webhook', DeploymentOutcome::CODE_PROVIDER_CREDENTIAL_REJECTED ) );
		$fingerprint            = $this->monitor()->fingerprint();
		$_POST['state']         = \RAN\Admin\wp_create_nonce( DeploymentAdminController::NONCE_ACTION . ':' . $fingerprint );
		$this->database->rows[] = $this->row( 2, 'second', 'second', 'webhook', DeploymentOutcome::CODE_PROVIDER_CREDENTIAL_REJECTED );
		$result                 = ( new DeploymentAdminController( $this->createStub( Dashboard::class ), monitor: $this->monitor() ) )->handle();
		self::assertSame( 409, $result['status'] );
		self::assertSame( array(), $GLOBALS['ran_booster_repository_admin_user_meta'] );
	}

	public function test_notice_keeps_unavailable_history_stable_until_the_next_request(): void {
		$this->database->rows       = array( $this->row( 1, 'affected', 'affected', 'webhook', DeploymentOutcome::CODE_PROVIDER_CREDENTIAL_REJECTED ) );
		$this->database->fail_reads = true;
		$notice                     = new DeploymentAdminPresenter( $this->monitor() );

		self::assertFalse( $notice->should_render() );
		$this->database->fail_reads = false;
		self::assertFalse( $notice->should_render() );
		self::assertTrue( ( new DeploymentAdminPresenter( $this->monitor() ) )->should_render() );
	}

	public function test_dismissal_rejects_unauthorized_invalid_nonce_and_persistence_failure(): void {
		$this->database->rows = array(
			$this->row( 1, 'affected', 'affected', 'webhook', DeploymentOutcome::CODE_PROVIDER_CREDENTIAL_REJECTED ),
		);
		$monitor              = $this->monitor();
		$controller           = new DeploymentAdminController( $this->createStub( Dashboard::class ), monitor: $monitor );
		$_POST['state']       = \RAN\Admin\wp_create_nonce( DeploymentAdminController::NONCE_ACTION . ':' . $monitor->fingerprint() );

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
		$this->database->rows = array(
			$this->row( 1, 'affected', 'example', 'webhook', DeploymentOutcome::CODE_PROVIDER_CREDENTIAL_REJECTED ),
		);
		$plugin               = $this->plugin();
		$rows                 = new ManagedPluginFailureRows(
			new class( $plugin ) extends PluginRepository {

				public function __construct( private Plugin $plugin ) {
				}

				/** @return array<string, Plugin> */
				public function all_booster_plugins(): array {
					return array( $this->plugin->get_identifier() => $this->plugin );
				}
			},
			$this->monitor()
		);

		$rows->register();

		$registrations = $GLOBALS['ran_booster_background_failure_actions']['after_plugin_row_example/example.php'] ?? array();
		self::assertCount( 1, $registrations );
		ob_start();
		$registrations[0]['callback']( 'example/example.php' );
		$html = (string) ob_get_clean();

		self::assertStringContainsString( 'plugin-update-tr', $html );
		self::assertStringContainsString( 'notice-error', $html );
		self::assertStringContainsString( 'class="update-message notice inline notice-error notice-alt" data-ran-booster-ui-notice', $html );
		self::assertStringContainsString( 'data-ran-booster-ui-notice-intent="error" data-ran-booster-ui-notice-scope="global"', $html );
		self::assertStringContainsString( '<div data-ran-booster-ui-notice-content>', $html );
		self::assertStringContainsString( 'Git provider rejected', $html );
		self::assertStringContainsString( 'Replace credential', $html );
		self::assertStringContainsString( 'tab=gh&amp;view=credentials&amp;replace_credential=profile_123', $html );

		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = false;
		ob_start();
		$registrations[0]['callback']( 'example/example.php' );
		$locked = (string) ob_get_clean();

		self::assertStringContainsString( 'Review deployment</a>', $locked );
		self::assertStringNotContainsString( 'replace_credential=', $locked );
		self::assertStringNotContainsString( 'Replace credential</a>', $locked );
	}

	public function test_email_is_limited_to_background_failures_and_contains_only_safe_actionable_data(): void {
		$email   = new BackgroundDeploymentFailureEmail();
		$failure = DeploymentAttempt::from_database(
			$this->row( 1, 'affected', 'example', 'webhook', DeploymentOutcome::CODE_PROVIDER_CREDENTIAL_REJECTED )
		);

		self::assertTrue( $email->notify( $failure ) );
		self::assertCount( 1, $GLOBALS['ran_booster_background_failure_mail'] );
		$sent = $GLOBALS['ran_booster_background_failure_mail'][0];
		self::assertSame( 'admin@example.test', $sent['to'] );
		self::assertStringContainsString( 'Example & Site', $sent['subject'] );
		self::assertStringContainsString( 'Git provider rejected', $sent['message'] );
		self::assertStringContainsString( 'Reference:', $sent['message'] );
		self::assertStringNotContainsString( 'profile_123', $sent['message'] );
		self::assertStringNotContainsString( 'secret-canary', $sent['message'] );

		$manual  = DeploymentAttempt::from_database(
			$this->row( 2, 'manual-failure', 'example', 'manual', DeploymentOutcome::CODE_PROVIDER_CREDENTIAL_REJECTED )
		);
		$success = DeploymentAttempt::from_database(
			$this->row( 3, 'success', 'example', 'webhook', DeploymentOutcome::CODE_DEPLOYED )
		);
		self::assertFalse( $email->notify( $manual ) );
		self::assertFalse( $email->notify( $success ) );
		self::assertCount( 1, $GLOBALS['ran_booster_background_failure_mail'] );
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

	public function test_background_notice_uses_exact_retained_fact_but_email_and_filter_do_not(): void {
		$row                                     = $this->row( 1, 'working-copy', 'example', 'webhook', DeploymentOutcome::CODE_POLICY_BLOCKED );
		$this->database->rows                    = array( $row );
		$GLOBALS['ran_booster_activity_options'] = array( \RAN\Activity\ActivityStore::VERSION_OPTION => \RAN\Activity\ActivityStore::SCHEMA_VERSION );
		$db                                      = new \RAN\Tests\Activity\ActivityConnection();
		$facts                                   = array(
			'branch_refusal'                 => 'target_is_working_copy',
			'deployment_attempt_id'          => 1,
			'deployment_source'              => 'webhook',
			'deployment_state'               => 'failed',
			'deployment_outcome'             => 'policy_blocked',
			'deployment_mutation_started_at' => null,
		);
		foreach ( array( 1, 2, 3 ) as $fact_id ) {
			$facts['deployment_attempt_id']                 = 2 === $fact_id ? 2 : 1;
			$this->database->rows[0]['mutation_started_at'] = 3 === $fact_id ? '2026-07-23 12:01:00' : null;
			$db->read_results                               = array(
				array(
					array(
						'correlation'  => $row['correlation_id'],
						'provenance'   => 'core',
						'operation'    => 'update',
						'subject_type' => 'plugin',
						'status'       => 'failed',
						'reason'       => 'policy_blocked',
						'facts'        => \RAN\Admin\wp_json_encode( $facts ),
					),
				),
			);
			$presenter                                      = new DeploymentAdminPresenter( $this->monitor(), attempts: $this->attempts, activity_store: new \RAN\Activity\ActivityStore( $db ) );
			ob_start();
			$presenter->render();
			$html = (string) ob_get_clean();
			self::assertStringContainsString( 1 === $fact_id ? 'version-controlled working copy' : 'A package update policy blocked', $html );
		}
		self::assertTrue( ( new BackgroundDeploymentFailureEmail() )->notify( DeploymentAttempt::from_database( $row ) ) );
		$export = \RAN\Admin\wp_json_encode( array( $GLOBALS['ran_booster_background_failure_mail'], $GLOBALS['ran_booster_background_failure_filter_context'] ) );
		self::assertIsString( $export );
		self::assertStringNotContainsString( 'branch_refusal', $export );
		self::assertStringNotContainsString( 'target_is_working_copy', $export );
	}

	private function monitor(): BackgroundDeploymentFailureMonitor {
		return new BackgroundDeploymentFailureMonitor( $this->attempts, new ProviderRegistry() );
	}

	private function plugin(): Plugin {
		$plugin = Plugin::from_wp_array(
			'example/example.php',
			array(
				'Name'        => 'Example',
				'PluginURI'   => '',
				'Version'     => '1.0.0',
				'Description' => '',
				'Author'      => '',
				'AuthorURI'   => '',
				'TextDomain'  => '',
				'DomainPath'  => '',
				'Network'     => false,
				'Title'       => 'Example',
				'AuthorName'  => '',
			)
		);
		$plugin->set_repository( new ManagedRepository( 'gh', 'owner/example', 'R_example', 'main', true, 'profile_123' ) );
		$plugin->set_deployment_policy( DeploymentPolicy::AUTOMATIC );

		return $plugin;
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
