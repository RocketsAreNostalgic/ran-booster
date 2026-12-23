<?php
/**
 * Package settings branch-change save, deployment, and rollback conflict tests.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

require_once dirname( __DIR__ ) . '/Support/WPError.php';
require_once dirname( __DIR__ ) . '/WordPress/ReleaseRecheckWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Settings/GeneralPreferenceStoreWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Activity/ActivityWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Activity/ActivityConnection.php';
require_once dirname( __DIR__ ) . '/Deployment/AttemptRepositoryDatabase.php';

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\Activity\ActivityStore;
use RAN\Admin\PackageAdminController;
use RAN\Admin\PackagePagePresenter;
use RAN\PackageRepositoryRequestResolver;
use RAN\Admin\ProviderSettingsPresenter;
use RAN\Booster;
use RAN\Dashboard;
use RAN\Deployment\CredentialShapedRef;
use RAN\Deployment\DeploymentAttemptRepository;
use RAN\Deployment\DeploymentCheckFailure;
use RAN\Deployment\DeploymentCoordinator;
use RAN\Deployment\DeploymentOutcome;
use RAN\Deployment\DeploymentPolicy;
use RAN\Deployment\DeploymentRequest;
use RAN\Deployment\DeploymentState;
use RAN\Deployment\DeploymentStorageFailure;
use RAN\Deployment\PackageSourceGate;
use RAN\ManagedRepository;
use RAN\Package;
use RAN\PackageOperation;
use RAN\PackageOperationService;
use RAN\PackageRemoval\PackageRemovalGateway;
use RAN\PackageRemoval\PackageRemovalService;
use RAN\PackageSource;
use RAN\Plugin;
use RAN\RepositoryProvider\ArchiveRequest;
use RAN\RepositoryProvider\PreparedArchive;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderDiagnosticRequest;
use RAN\RepositoryProvider\ProviderDiagnostics;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\RepositoryDescriptor;
use RAN\RepositoryProvider\RepositoryLookupRequest;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\Storage\Database;
use RAN\Storage\PackageMutationResult;
use RAN\Storage\PackageStorageOperation;
use RAN\Storage\PluginNotFound;
use RAN\Storage\PluginRepository;
use RAN\Storage\RepositorySourceGuard;
use RAN\Storage\ThemeNotFound;
use RAN\Storage\ThemeRepository;
use RAN\Tests\Activity\ActivityConnection;
use RAN\Tests\Deployment\AttemptRepositoryDatabase;
use RAN\Tests\Support\CapturesBoosterLog;
use RAN\Tests\Support\RepositorySourceGuardDatabase;
use RAN\Theme;
use RAN\Troubleshooting\TroubleshootingService;
use RAN\WordPress\WordPressUpdaterLock;

final class PackageBranchChangeSaveTest extends TestCase {
	use CapturesBoosterLog;

	private const ADOPTION_TOKEN = 'gh:R_example:11111111-1111-4111-8111-111111111111';

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		$_POST                                     = array();
		$_GET                                      = array();
		$GLOBALS['ran_booster_test_status_header'] = null;
		$GLOBALS['ran_booster_test_capabilities']  = array();
		$GLOBALS['ran_booster_admin_view_filters'] = array();
		$GLOBALS['ran_booster_admin_test_translations']       = array();
		$GLOBALS['ran_booster_package_view_translations']     = array();
		$GLOBALS['ran_booster_repository_admin_translations'] = array();
		unset(
			$GLOBALS['ran_booster_test_environment_type'],
			$GLOBALS['ran_booster_general_preference_raw'],
			$GLOBALS['ran_booster_general_preference_cached_option'],
			$GLOBALS['ran_booster_activity_options']
		);
		$this->reset_source_gate();
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
		$this->stop_log_capture();
		$_POST = array();
		$_GET  = array();
		unset(
			$GLOBALS['ran_booster_test_status_header'],
			$GLOBALS['ran_booster_test_capabilities'],
			$GLOBALS['ran_booster_test_environment_type'],
			$GLOBALS['ran_booster_general_preference_raw'],
			$GLOBALS['ran_booster_general_preference_cached_option'],
			$GLOBALS['ran_booster_activity_options']
		);
		$this->reset_source_gate();
	}

	/** @return list<array{'plugin'|'theme', string, string}> */
	public static function package_types(): array {
		return array(
			array( 'plugin', 'example/example.php', 'Plugin' ),
			array( 'theme', 'example', 'Theme' ),
		);
	}

	/** @param 'plugin'|'theme' $type */
	#[DataProvider( 'package_types' )]
	public function test_branch_change_save_installs_new_branch_and_redirects_with_saved_and_updated_notice(
		string $type,
		string $identifier,
		string $label
	): void {
		$plugin      = 'plugin' === $type ? $this->plugin() : $this->plugin( 'other/other.php', 'R_other' );
		$theme       = 'theme' === $type ? $this->theme() : $this->theme( 'other', 'R_other' );
		$coordinator = new BranchChangeSaveCoordinator();
		$dashboard   = $this->dashboard( $coordinator, $plugin, $theme );

		$redirect = $dashboard->post_package_operation(
			'edit-' . $type,
			$this->edit_input( $type, array( 'branch' => 'develop' ) )
		);

		self::assertIsString( $redirect );
		self::assertSame( 1, $coordinator->calls );
		self::assertInstanceOf( PackageOperation::class, $coordinator->last_command );
		self::assertSame( 'update', $coordinator->last_command->operation );
		self::assertSame( $type, $coordinator->last_command->package_type );
		self::assertSame( 'develop', $coordinator->last_command->expected_package['branch'] ?? null );
		$saved = 'plugin' === $type ? $plugin : $theme;
		self::assertSame( 'develop', $saved->get_branch() );

		$query = $this->redirect_query( $redirect );
		self::assertSame( 'edit-installed', $query['ran_booster_result'] );
		self::assertSame( $identifier, $query['package'] );
		self::assertArrayHasKey( 'ran_booster_repository_branch_check', $query, 'Save and check must still run branch readiness check after branch-change install.' );
		self::assertArrayHasKey( '_ran_booster_repository_branch_nonce', $query );
		self::assertNotFalse(
			wp_verify_nonce(
				$query['_ran_booster_repository_branch_nonce'],
				PackageAdminController::repository_branch_check_action( $saved, $type )
			)
		);

		$_GET   = $query;
		$notice = ( new PackageAdminController() )->add_success_notice( $dashboard, $type );
		self::assertSame(
			array(
				'operation'  => 'edit',
				'identifier' => $identifier,
			),
			$notice
		);
		self::assertSame(
			array(
				'type'          => 'success',
				'message'       => $label . ' was successfully saved and updated.',
				'feedback'      => 'package_edit_installed',
				'saved_package' => $identifier,
				'saved_type'    => $type,
			),
			$dashboard->messages[0]
		);
	}

	public function test_empty_branch_resolves_default_and_installs_only_when_it_differs_from_stored(): void {
		$provider  = new BranchChangeSaveProvider( default_branch: 'main' );
		$providers = new ProviderRegistry( array( $provider ) );

		// Stored on 'develop'; blank branch resolves to repository default 'main'.
		// First submit without signed confirmation refuses and records switch_confirm for 'main'.
		$plugin_diff      = $this->plugin( branch: 'develop' );
		$coordinator_diff = new BranchChangeSaveCoordinator();
		$dashboard_diff   = $this->dashboard( $coordinator_diff, $plugin_diff );
		$controller_diff  = new PackageAdminController(
			operations: $this->service( new BranchChangeSavePluginRepository( $plugin_diff ), new BranchChangeSaveThemeRepository( $this->theme() ), $coordinator_diff ),
			repositories: new PackageRepositoryRequestResolver( $providers ),
			plugins: new BranchChangeSavePluginRepository( $plugin_diff ),
			themes: new BranchChangeSaveThemeRepository( $this->theme() ),
			providers: $providers
		);

		$unconfirmed_diff = $controller_diff->manage(
			$dashboard_diff,
			'edit-plugin',
			$this->edit_input(
				'plugin',
				array(
					'branch'          => '',
					'expected_branch' => 'develop',
				)
			),
			true
		);
		self::assertFalse( $unconfirmed_diff );
		self::assertSame( 0, $coordinator_diff->calls );
		self::assertSame( 'develop', $plugin_diff->get_branch() );
		$confirm_state = PackageAdminController::take_branch_field_result( 'edit:plugin' );
		self::assertIsArray( $confirm_state );
		self::assertSame( 'switch_confirm', $confirm_state['mode'] );
		self::assertSame( 'main', $confirm_state['data']['target_branch'] );

		// Re-submitting with the signed commit-bound confirmation installs 'main' pinned to the reviewed commit.
		$redirect_diff = $controller_diff->manage(
			$dashboard_diff,
			'edit-plugin',
			$this->edit_input(
				'plugin',
				array(
					'branch'                        => '',
					'expected_branch'               => 'develop',
					'confirm_branch_switch'         => '1',
					'confirmed_branch'              => (string) $confirm_state['data']['target_branch'],
					'confirmed_commit'              => (string) $confirm_state['data']['commit'],
					'confirmed_subdirectory'        => (string) $confirm_state['data']['subdirectory'],
					'confirmed_branch_switch_nonce' => (string) $confirm_state['data']['confirm_nonce'],
				)
			),
			true
		);
		self::assertIsString( $redirect_diff );
		self::assertSame( 1, $coordinator_diff->calls );
		self::assertSame( 'a1b2c3d4e5f60718293a4b5c6d7e8f9012345678', $coordinator_diff->last_command?->selected_commit );
		self::assertSame( 'main', $plugin_diff->get_branch() );
		self::assertSame( 'edit-installed', $this->redirect_query( $redirect_diff )['ran_booster_result'] );

		// Stored on 'main'; blank branch resolves to repository default 'main' -> unchanged, no reinstall.
		$plugin_same      = $this->plugin( branch: 'main' );
		$coordinator_same = new BranchChangeSaveCoordinator();
		$dashboard_same   = $this->dashboard( $coordinator_same, $plugin_same );
		$controller_same  = new PackageAdminController(
			operations: $this->service( new BranchChangeSavePluginRepository( $plugin_same ), new BranchChangeSaveThemeRepository( $this->theme() ), $coordinator_same ),
			repositories: new PackageRepositoryRequestResolver( $providers ),
			plugins: new BranchChangeSavePluginRepository( $plugin_same ),
			themes: new BranchChangeSaveThemeRepository( $this->theme() ),
			providers: $providers
		);

		$redirect_same = $controller_same->manage(
			$dashboard_same,
			'edit-plugin',
			$this->edit_input( 'plugin', array( 'branch' => '' ) ),
			true
		);
		self::assertIsString( $redirect_same );
		self::assertSame( 0, $coordinator_same->calls );
		self::assertSame( 'main', $plugin_same->get_branch() );
		self::assertSame( 'edit', $this->redirect_query( $redirect_same )['ran_booster_result'] );
	}

	public function test_unchanged_branch_and_release_managed_edits_never_trigger_branch_install(): void {
		$branch_plugin = $this->plugin();
		$coordinator   = new BranchChangeSaveCoordinator();
		$dashboard     = $this->dashboard( $coordinator, $branch_plugin );

		$redirect = $dashboard->post_package_operation(
			'edit-plugin',
			$this->edit_input(
				'plugin',
				array(
					'branch'            => 'main',
					'deployment_policy' => DeploymentPolicy::AUTOMATIC->value,
				)
			)
		);
		self::assertIsString( $redirect );
		self::assertSame( 0, $coordinator->calls );
		self::assertSame( 'edit', $this->redirect_query( $redirect )['ran_booster_result'] );

		$release_plugin = $this->plugin();
		$release_plugin->set_source( PackageSource::RELEASE_ASSET, 2 );
		$release_coordinator = new BranchChangeSaveCoordinator();
		$release_dashboard   = $this->dashboard( $release_coordinator, $release_plugin, $this->theme( 'other', 'R_other' ) );

		$release_redirect = $release_dashboard->post_package_operation(
			'edit-plugin',
			$this->edit_input(
				'plugin',
				array(
					'branch'                   => 'develop',
					'expected_source'          => PackageSource::RELEASE_ASSET->value,
					'expected_source_revision' => '2',
				)
			)
		);
		self::assertIsString( $release_redirect );
		self::assertSame( 0, $release_coordinator->calls );
		self::assertSame( 'main', $release_plugin->get_branch() );
		self::assertSame( 'edit', $this->redirect_query( $release_redirect )['ran_booster_result'] );
	}

	public function test_branch_change_while_updates_disabled_refuses_fail_closed_and_keeps_stored_branch(): void {
		// Staying Disabled while changing branch: fails closed before DB edit or deploy.
		$disabled_plugin = $this->plugin();
		$disabled_plugin->set_deployment_policy( DeploymentPolicy::DISABLED );
		$plugins     = new BranchChangeSavePluginRepository( $disabled_plugin );
		$coordinator = new BranchChangeSaveCoordinator();
		$dashboard   = $this->dashboard( $coordinator, $disabled_plugin, plugins: $plugins );

		$result = $dashboard->post_package_operation(
			'edit-plugin',
			$this->edit_input(
				'plugin',
				array(
					'branch'                     => 'develop',
					'deployment_policy'          => DeploymentPolicy::DISABLED->value,
					'expected_deployment_policy' => DeploymentPolicy::DISABLED->value,
				)
			)
		);

		self::assertFalse( $result );
		self::assertSame( 0, $coordinator->calls );
		self::assertSame( 0, $plugins->edit_calls );
		self::assertSame( 'main', $disabled_plugin->get_branch() );
		self::assertSame( 'ran_booster_refused_policy_blocked', $dashboard->messages[0]['code'] );

		// Turning Updates Disabled in the same save as changing branch: refuses both and keeps stored branch + policy.
		$manual_plugin  = $this->plugin();
		$manual_plugins = new BranchChangeSavePluginRepository( $manual_plugin );
		$manual_coord   = new BranchChangeSaveCoordinator();
		$manual_dash    = $this->dashboard( $manual_coord, $manual_plugin, plugins: $manual_plugins );

		$manual_result = $manual_dash->post_package_operation(
			'edit-plugin',
			$this->edit_input(
				'plugin',
				array(
					'branch'            => 'develop',
					'deployment_policy' => DeploymentPolicy::DISABLED->value,
				)
			)
		);

		self::assertFalse( $manual_result );
		self::assertSame( 0, $manual_coord->calls );
		self::assertSame( 0, $manual_plugins->edit_calls );
		self::assertSame( 'main', $manual_plugin->get_branch() );
		self::assertSame( DeploymentPolicy::MANUAL, $manual_plugin->get_deployment_policy() );
		self::assertSame( 'ran_booster_refused_policy_blocked', $manual_dash->messages[0]['code'] );

		// Switching Disabled -> Manual in the same save as changing branch: installs new branch and commits both.
		$enabling_plugin = $this->plugin();
		$enabling_plugin->set_deployment_policy( DeploymentPolicy::DISABLED );
		$enabling_coord = new BranchChangeSaveCoordinator();
		$enabling_dash  = $this->dashboard( $enabling_coord, $enabling_plugin );

		$enabling_redirect = $enabling_dash->post_package_operation(
			'edit-plugin',
			$this->edit_input(
				'plugin',
				array(
					'branch'                     => 'develop',
					'deployment_policy'          => DeploymentPolicy::MANUAL->value,
					'expected_deployment_policy' => DeploymentPolicy::DISABLED->value,
				)
			)
		);

		self::assertIsString( $enabling_redirect );
		self::assertSame( 1, $enabling_coord->calls );
		self::assertSame( 'develop', $enabling_plugin->get_branch() );
		self::assertSame( DeploymentPolicy::MANUAL, $enabling_plugin->get_deployment_policy() );
	}

	public function test_branch_change_while_branch_sources_paused_refuses_fail_closed_and_keeps_stored_branch(): void {
		$GLOBALS['ran_booster_test_environment_type']  = 'production';
		$GLOBALS['ran_booster_general_preference_raw'] = \RAN\Settings\maybe_serialize( array() );
		$this->reset_source_gate();

		$plugin      = $this->plugin();
		$plugins     = new BranchChangeSavePluginRepository( $plugin );
		$coordinator = new BranchChangeSaveCoordinator();
		$dashboard   = $this->dashboard( $coordinator, $plugin, plugins: $plugins );

		$result = $dashboard->post_package_operation(
			'edit-plugin',
			$this->edit_input( 'plugin', array( 'branch' => 'develop' ) )
		);

		self::assertFalse( $result );
		self::assertSame( 0, $coordinator->calls );
		self::assertSame( 0, $plugins->edit_calls );
		self::assertSame( 'main', $plugin->get_branch() );
		self::assertSame( 'warning', $dashboard->messages[0]['type'] );
		self::assertSame( 'ran_booster_refused_source_paused', $dashboard->messages[0]['code'] );
		self::assertStringContainsString( 'No files were changed.', $dashboard->messages[0]['message'] );
	}

	public function test_paused_reinstall_from_package_edit_and_list_renders_warning_notice_never_error(): void {
		$GLOBALS['ran_booster_test_environment_type']  = 'production';
		$GLOBALS['ran_booster_general_preference_raw'] = \RAN\Settings\maybe_serialize( array() );
		$this->reset_source_gate();

		// Package Edit: Save and reinstall keeps the info save notice and emits the paused refusal as a warning.
		$edit_plugin               = $this->plugin();
		$edit_coordinator          = new BranchChangeSaveCoordinator();
		$edit_coordinator->failure = new \RAN\Deployment\DeploymentCheckFailure( 'source_paused', 'Paused.' );
		$edit_dashboard            = $this->dashboard( $edit_coordinator, $edit_plugin );

		self::assertFalse(
			$edit_dashboard->post_package_operation(
				'edit-plugin',
				$this->edit_input( 'plugin', array( 'reinstall_after_save' => '1' ) )
			)
		);
		self::assertSame( 1, $edit_coordinator->calls );
		self::assertCount( 2, $edit_dashboard->messages );
		self::assertSame( 'info', $edit_dashboard->messages[0]['type'] );
		self::assertSame( 'Package settings were saved before the reinstall.', $edit_dashboard->messages[0]['message'] );
		self::assertSame( 'warning', $edit_dashboard->messages[1]['type'] );
		self::assertSame( 'ran_booster_refused_source_paused', $edit_dashboard->messages[1]['code'] );
		self::assertSame( 'package_update_failed', $edit_dashboard->messages[1]['feedback'] );

		$messages = $edit_dashboard->messages;
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/notices.php';
		$edit_html = (string) ob_get_clean();

		self::assertStringContainsString( 'Package settings were saved before the reinstall.', $edit_html );
		self::assertStringContainsString( 'notice-warning', $edit_html );
		self::assertStringContainsString( 'is-warning', $edit_html );
		self::assertStringContainsString( 'data-ran-booster-ui-notice-intent="warning"', $edit_html );
		self::assertStringContainsString( 'No files were changed.', $edit_html );
		self::assertStringNotContainsString( 'notice-error', $edit_html );
		self::assertStringNotContainsString( 'is-error', $edit_html );
		self::assertStringNotContainsString( 'data-ran-booster-ui-notice-intent="error"', $edit_html );

		// Package List: Row Reinstall emits the same warning refusal and never an error notice.
		$list_plugin               = $this->plugin();
		$list_coordinator          = new BranchChangeSaveCoordinator();
		$list_coordinator->failure = new \RAN\Deployment\DeploymentCheckFailure( 'source_paused', 'Paused.' );
		$list_dashboard            = $this->dashboard( $list_coordinator, $list_plugin );

		self::assertFalse(
			$list_dashboard->post_package_operation(
				'update-plugin',
				$this->edit_input( 'plugin' )
			)
		);
		self::assertSame( 1, $list_coordinator->calls );
		self::assertCount( 1, $list_dashboard->messages );
		self::assertSame( 'warning', $list_dashboard->messages[0]['type'] );
		self::assertSame( 'ran_booster_refused_source_paused', $list_dashboard->messages[0]['code'] );

		$messages = $list_dashboard->messages;
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/notices.php';
		$list_html = (string) ob_get_clean();

		self::assertStringContainsString( 'notice-warning', $list_html );
		self::assertStringContainsString( 'is-warning', $list_html );
		self::assertStringContainsString( 'data-ran-booster-ui-notice-intent="warning"', $list_html );
		self::assertStringNotContainsString( 'notice-error', $list_html );
		self::assertStringNotContainsString( 'is-error', $list_html );
		self::assertStringNotContainsString( 'data-ran-booster-ui-notice-intent="error"', $list_html );
	}

	public function test_saved_reinstall_refusal_clears_attempted_submission_while_failed_edit_keeps_it(): void {
		$GLOBALS['ran_booster_test_environment_type']  = 'production';
		$GLOBALS['ran_booster_general_preference_raw'] = \RAN\Settings\maybe_serialize( array() );
		$this->reset_source_gate();

		$requested_submission = new \ReflectionMethod( Dashboard::class, 'requested_package_submission' );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Test fixture saves and restores $_POST around controller calls.
		$previous_post = $_POST;
		try {
			// Saved edit followed by a refused source_paused reinstall must NOT emit data-ran-booster-attempted.
			$saved_plugin               = $this->plugin();
			$saved_coordinator          = new BranchChangeSaveCoordinator();
			$saved_coordinator->failure = new \RAN\Deployment\DeploymentCheckFailure( 'source_paused', 'Paused.' );
			$saved_dashboard            = $this->dashboard( $saved_coordinator, $saved_plugin );
			$reinstall_input            = $this->edit_input(
				'plugin',
				array(
					'action'               => 'edit-plugin',
					'reinstall_after_save' => '1',
				)
			);
			$_POST['ran_booster']       = $reinstall_input;

			self::assertFalse( $saved_dashboard->post_package_operation( 'edit-plugin', $reinstall_input ) );
			self::assertNull( $requested_submission->invoke( $saved_dashboard ), 'A saved reinstall refusal clears form repopulation so the saved baseline is clean.' );
			$saved_edit_html = $this->render_edit_view( PackagePagePresenter::plugin(), $saved_plugin, null, false, true, true, $saved_dashboard );
			self::assertStringNotContainsString( 'data-ran-booster-attempted', $saved_edit_html );

			// Contrast: a failed edit save (refused before saving) still keeps the attempted submission and data-ran-booster-attempted.
			$failed_plugin        = $this->plugin();
			$failed_coordinator   = new BranchChangeSaveCoordinator();
			$failed_dashboard     = $this->dashboard( $failed_coordinator, $failed_plugin );
			$branch_change_input  = $this->edit_input(
				'plugin',
				array(
					'action' => 'edit-plugin',
					'branch' => 'develop',
				)
			);
			$_POST['ran_booster'] = $branch_change_input;

			self::assertFalse( $failed_dashboard->post_package_operation( 'edit-plugin', $branch_change_input ) );
			self::assertSame( $branch_change_input, $requested_submission->invoke( $failed_dashboard ) );
			$failed_edit_html = $this->render_edit_view( PackagePagePresenter::plugin(), $failed_plugin, null, false, true, true, $failed_dashboard );
			self::assertStringContainsString( 'data-ran-booster-attempted', $failed_edit_html );
		} finally {
			$_POST = $previous_post;
		}
	}

	public function test_working_copy_refusal_reports_working_copy_copy_and_restores_stored_branch(): void {
		$correlation                             = str_repeat( 'c', 32 );
		$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
		$activity_db                             = new ActivityConnection();
		$activity_db->read_results               = array(
			array(
				(object) array(
					'id'               => 11,
					'created_at'       => '2026-12-05 01:00:00',
					'provenance'       => 'core',
					'provider'         => 'gh',
					'operation'        => 'update',
					'subject_type'     => 'plugin',
					'subject_identity' => 'example/example.php',
					'adoption_token'   => self::ADOPTION_TOKEN,
					'context_key'      => null,
					'status'           => 'failed',
					'reason'           => 'policy_blocked',
					'correlation'      => $correlation,
					'facts'            => (string) wp_json_encode(
						array(
							'deployment_attempt_id' => 7,
							'deployment_source'     => 'manual',
							'deployment_state'      => 'failed',
							'deployment_outcome'    => 'policy_blocked',
							'deployment_mutation_started_at' => null,
							'branch_refusal'        => 'target_is_working_copy',
						)
					),
				),
			),
		);
		$plugin                                  = $this->plugin();
		$coordinator                             = new BranchChangeSaveCoordinator();
		$coordinator->result                     = array(
			'status'         => 'failed',
			'correlation_id' => $correlation,
			'outcome_code'   => DeploymentOutcome::CODE_POLICY_BLOCKED,
		);
		$dashboard                               = $this->dashboard( $coordinator, $plugin, activity_store: new ActivityStore( $activity_db ) );

		$result = $dashboard->post_package_operation(
			'edit-plugin',
			$this->edit_input( 'plugin', array( 'branch' => 'develop' ) )
		);

		self::assertFalse( $result );
		self::assertSame( 1, $coordinator->calls );
		self::assertSame( 'main', $plugin->get_branch(), 'Stored branch must stay unchanged when working copy is refused.' );
		self::assertSame( 'error', $dashboard->messages[0]['type'] );
		self::assertSame( 'package_update_failed', $dashboard->messages[0]['feedback'] );
		self::assertStringContainsString( 'version-controlled working copy', $dashboard->messages[0]['message'] );
	}

	/** @return array<string, array{string, bool}> */
	public static function deploy_failure_outcomes(): array {
		return array(
			'provider credential rejected'    => array( DeploymentOutcome::CODE_PROVIDER_CREDENTIAL_REJECTED, false ),
			'provider failed'                 => array( DeploymentOutcome::CODE_PROVIDER_FAILED, false ),
			'archive zip invalid'             => array( DeploymentOutcome::CODE_ARCHIVE_ZIP_INVALID, false ),
			'downgrade blocked'               => array( DeploymentOutcome::CODE_DOWNGRADE_BLOCKED, false ),
			'lock unavailable with busy lock' => array( DeploymentOutcome::CODE_LOCK_UNAVAILABLE, true ),
		);
	}

	#[DataProvider( 'deploy_failure_outcomes' )]
	public function test_failed_install_restores_prior_branch_policy_credential_and_subdirectory(
		string $outcome_code,
		bool $lock_busy_during_restore
	): void {
		$plugin = $this->plugin( branch: 'main', credential_id: 'cred-old', subdirectory: 'packages/old' );
		$plugin->set_deployment_policy( DeploymentPolicy::AUTOMATIC );
		$lock                = new BranchChangeSaveUpdaterLock();
		$coordinator         = new BranchChangeSaveCoordinator();
		$coordinator->result = array(
			'status'         => 'failed',
			'correlation_id' => str_repeat( 'e', 32 ),
			'outcome_code'   => $outcome_code,
		);
		if ( $lock_busy_during_restore ) {
			$coordinator->on_execute = static function () use ( $lock ): void {
				$lock->occupied = true;
			};
		}
		$dashboard = $this->dashboard( $coordinator, $plugin, lock: $lock );

		$result = $dashboard->post_package_operation(
			'edit-plugin',
			$this->edit_input(
				'plugin',
				array(
					'branch'                     => 'develop',
					'credential_id'              => 'cred-new',
					'subdirectory'               => 'packages/new',
					'private'                    => '1',
					'deployment_policy'          => DeploymentPolicy::MANUAL->value,
					'expected_branch'            => 'main',
					'expected_credential_id'     => 'cred-old',
					'expected_subdirectory'      => 'packages/old',
					'expected_private'           => '1',
					'expected_deployment_policy' => DeploymentPolicy::AUTOMATIC->value,
				)
			)
		);

		self::assertFalse( $result );
		self::assertSame( 'main', $plugin->get_branch() );
		self::assertSame( 'cred-old', $plugin->get_credential_id() );
		self::assertSame( 'packages/old', $plugin->get_subdirectory() );
		self::assertSame( DeploymentPolicy::AUTOMATIC, $plugin->get_deployment_policy() );
		self::assertSame( 'package_update_failed', $dashboard->messages[0]['feedback'] );
	}

	public function test_thrown_deployment_storage_failure_restores_stored_branch(): void {
		$plugin               = $this->plugin();
		$coordinator          = new BranchChangeSaveCoordinator();
		$coordinator->failure = DeploymentStorageFailure::contention(
			array(
				'id'             => 9,
				'correlation_id' => str_repeat( 'a', 32 ),
				'state'          => 'running',
				'package_type'   => 'plugin',
				'package_slug'   => 'example',
			)
		);
		$dashboard            = $this->dashboard( $coordinator, $plugin );

		$result = $dashboard->post_package_operation(
			'edit-plugin',
			$this->edit_input( 'plugin', array( 'branch' => 'develop' ) )
		);

		self::assertFalse( $result );
		self::assertSame( 'main', $plugin->get_branch() );
		self::assertSame( 409, $GLOBALS['ran_booster_test_status_header'] );
	}

	public function test_concurrent_edit_during_failed_deploy_is_not_clobbered_by_rollback(): void {
		$plugin                  = $this->plugin();
		$coordinator             = new BranchChangeSaveCoordinator();
		$coordinator->result     = array(
			'status'         => 'failed',
			'correlation_id' => str_repeat( 'b', 32 ),
			'outcome_code'   => DeploymentOutcome::CODE_PROVIDER_FAILED,
		);
		$coordinator->on_execute = static function () use ( $plugin ): void {
			// Another request concurrently updated the package to a newer source revision.
			$plugin->set_repository( new ManagedRepository( 'gh', 'owner/example', 'R_example', 'hotfix' ) );
			$plugin->set_source( PackageSource::BRANCH, 9 );
		};
		$dashboard               = $this->dashboard( $coordinator, $plugin );

		self::assertFalse(
			$dashboard->post_package_operation(
				'edit-plugin',
				$this->edit_input( 'plugin', array( 'branch' => 'develop' ) )
			)
		);
		self::assertSame( 'hotfix', $plugin->get_branch(), 'Rollback must not overwrite a newer concurrent revision.' );
	}

	public function test_concurrent_policy_only_save_during_failed_deploy_is_not_clobbered_by_rollback(): void {
		$correlation = str_repeat( 'c', 32 );
		$plugin      = $this->plugin( branch: 'main' );
		$plugin->set_deployment_policy( DeploymentPolicy::AUTOMATIC );
		$plugins                 = new BranchChangeSavePluginRepository( $plugin );
		$coordinator             = new BranchChangeSaveCoordinator();
		$coordinator->result     = array(
			'status'         => 'failed',
			'correlation_id' => $correlation,
			'outcome_code'   => DeploymentOutcome::CODE_DEPLOYMENT_SNAPSHOT_CHANGED,
		);
		$coordinator->on_execute = static function () use ( $plugin ): void {
			// Concurrent policy-only save to Disabled leaves source_revision unchanged.
			$plugin->set_deployment_policy( DeploymentPolicy::DISABLED );
		};
		$dashboard               = $this->dashboard( $coordinator, $plugin, plugins: $plugins );

		$this->start_log_capture();
		try {
			$result = $dashboard->post_package_operation(
				'edit-plugin',
				$this->edit_input(
					'plugin',
					array(
						'branch'                     => 'develop',
						'deployment_policy'          => DeploymentPolicy::AUTOMATIC->value,
						'expected_deployment_policy' => DeploymentPolicy::AUTOMATIC->value,
					)
				)
			);
			$lines  = $this->captured_log_lines();
		} finally {
			$this->stop_log_capture();
		}

		self::assertFalse( $result );
		self::assertSame( 1, $plugins->edit_calls, 'Rollback must skip rather than write over a concurrent policy-only save.' );
		self::assertSame( DeploymentPolicy::DISABLED, $plugin->get_deployment_policy() );
		self::assertSame( 'develop', $plugin->get_branch() );
		$conflict_lines = array_values( array_filter( $lines, static fn ( string $line ): bool => str_contains( $line, 'branch_change_rollback_skipped_conflict' ) ) );
		self::assertCount( 1, $conflict_lines );
		self::assertStringContainsString( $correlation, $conflict_lines[0] );
	}

	public function test_provider_failure_during_resolve_leaves_stored_branch_unchanged(): void {
		$plugin      = $this->plugin();
		$provider    = new BranchChangeSaveProvider( fail_archive: new \RuntimeException( 'Unauthorized', 401 ) );
		$providers   = new ProviderRegistry( array( $provider ) );
		$coordinator = new BranchChangeSaveCoordinator();
		$dashboard   = $this->dashboard( $coordinator, $plugin );
		$controller  = new PackageAdminController(
			operations: $this->service( new BranchChangeSavePluginRepository( $plugin ), new BranchChangeSaveThemeRepository( $this->theme() ), $coordinator ),
			repositories: new PackageRepositoryRequestResolver( $providers ),
			plugins: new BranchChangeSavePluginRepository( $plugin ),
			themes: new BranchChangeSaveThemeRepository( $this->theme() ),
			providers: $providers
		);

		$result = $controller->manage(
			$dashboard,
			'edit-plugin',
			$this->edit_input( 'plugin', array( 'branch' => 'develop' ) ),
			true
		);

		self::assertFalse( $result );
		self::assertSame( 0, $coordinator->calls );
		self::assertSame( 'main', $plugin->get_branch() );
		self::assertSame( 'ran_booster_repository_error', $dashboard->messages[0]['code'] );
	}

	public function test_reinstall_after_save_with_changed_branch_deploys_once_and_restores_on_failure(): void {
		// Success case: deploys once (not twice) and redirects with 'update'.
		$plugin_ok      = $this->plugin();
		$coordinator_ok = new BranchChangeSaveCoordinator();
		$dashboard_ok   = $this->dashboard( $coordinator_ok, $plugin_ok );

		$redirect = $dashboard_ok->post_package_operation(
			'edit-plugin',
			$this->edit_input(
				'plugin',
				array(
					'branch'               => 'develop',
					'reinstall_after_save' => '1',
				)
			)
		);
		self::assertIsString( $redirect );
		self::assertSame( 1, $coordinator_ok->calls );
		self::assertSame( 'develop', $plugin_ok->get_branch() );
		$reinstall_query = $this->redirect_query( $redirect );
		self::assertSame( 'update', $reinstall_query['ran_booster_result'] );
		self::assertArrayNotHasKey( 'ran_booster_repository_branch_check', $reinstall_query );

		// Failure case: restores branch and does not emit the misleading "settings were saved" info notice.
		$plugin_fail              = $this->plugin();
		$coordinator_fail         = new BranchChangeSaveCoordinator();
		$coordinator_fail->result = array(
			'status'         => 'failed',
			'correlation_id' => str_repeat( 'd', 32 ),
			'outcome_code'   => DeploymentOutcome::CODE_PROVIDER_FAILED,
		);
		$dashboard_fail           = $this->dashboard( $coordinator_fail, $plugin_fail );

		self::assertFalse(
			$dashboard_fail->post_package_operation(
				'edit-plugin',
				$this->edit_input(
					'plugin',
					array(
						'branch'               => 'develop',
						'reinstall_after_save' => '1',
					)
				)
			)
		);
		self::assertSame( 1, $coordinator_fail->calls );
		self::assertSame( 'main', $plugin_fail->get_branch() );
		self::assertCount( 1, $dashboard_fail->messages );
		self::assertSame( 'error', $dashboard_fail->messages[0]['type'] );
	}

	public function test_stale_branch_change_form_returns_conflict_without_deploying(): void {
		$plugin      = $this->plugin( branch: 'main' );
		$coordinator = new BranchChangeSaveCoordinator();
		$dashboard   = $this->dashboard( $coordinator, $plugin );

		$result = $dashboard->post_package_operation(
			'edit-plugin',
			$this->edit_input(
				'plugin',
				array(
					'branch'          => 'develop',
					'expected_branch' => 'other-branch',
				)
			)
		);

		self::assertFalse( $result );
		self::assertSame( 0, $coordinator->calls );
		self::assertSame( 'main', $plugin->get_branch() );
		self::assertSame( 409, $GLOBALS['ran_booster_test_status_header'] );
		self::assertSame( 'ran_booster_package_edit_conflict', $dashboard->messages[0]['code'] );
	}

	public function test_presenter_reads_deployed_commit_from_last_successful_attempt_only(): void {
		$plugin      = $this->plugin( branch: 'main' );
		$db          = new AttemptRepositoryDatabase();
		$request     = new DeploymentRequest(
			'owner/example',
			null,
			false,
			'main',
			'example',
			null,
			DeploymentPolicy::MANUAL,
			1,
			installed_identifier: 'example/example.php',
			adoption_token: self::ADOPTION_TOKEN
		);
		$db->rows[1] = array(
			'id'                      => 1,
			'correlation_id'          => str_repeat( '1', 32 ),
			'operation'               => 'update',
			'package_type'            => 'plugin',
			'package_slug'            => 'example',
			'provider'                => 'gh',
			'provider_repository_id'  => 'R_example',
			'source'                  => 'manual',
			'delivery_id'             => null,
			'delivery_digest'         => null,
			'requested_ref'           => 'main',
			'resolved_ref'            => 'a1b2c3d4e5f60718293a4b5c6d7e8f9012345678',
			'package_source'          => 'branch',
			'package_source_revision' => 1,
			'request_json'            => $request->to_json(),
			'state'                   => DeploymentState::SUCCEEDED->value,
			'outcome_code'            => DeploymentOutcome::CODE_DEPLOYED,
			'created_at'              => '2026-12-05 00:00:00',
			'started_at'              => '2026-12-05 00:00:01',
			'mutation_started_at'     => '2026-12-05 00:00:02',
			'finished_at'             => '2026-12-05 00:00:03',
			'resolved_at'             => null,
			'resolved_by'             => null,
		);
		$attempts    = new DeploymentAttemptRepository( $db, 'wp_ran_booster_deployment_attempts', database_lifecycle: $this->createStub( Database::class ) );

		$edit = PackagePagePresenter::plugin()->edit( $plugin, array(), null, 'branch', false, $attempts );
		self::assertSame( 'a1b2c3d', $edit['package_source']['deployed_commit'] );

		// A package on another branch does not attribute main's commit to develop.
		$other_branch = $this->plugin( branch: 'develop' );
		$edit_other   = PackagePagePresenter::plugin()->edit( $other_branch, array(), null, 'branch', false, $attempts );
		self::assertNull( $edit_other['package_source']['deployed_commit'] );

		// A package adopted without any successful attempt has no recorded commit.
		$empty_attempts = new DeploymentAttemptRepository( new AttemptRepositoryDatabase(), 'wp_ran_booster_deployment_attempts', database_lifecycle: $this->createStub( Database::class ) );
		$edit_empty     = PackagePagePresenter::plugin()->edit( $plugin, array(), null, 'branch', false, $empty_attempts );
		self::assertNull( $edit_empty['package_source']['deployed_commit'] );

		// A Releases package never reports a branch deployed commit.
		$release_plugin = $this->plugin( branch: 'main' );
		$release_plugin->set_source( PackageSource::RELEASE_ASSET, 2 );
		$edit_release = PackagePagePresenter::plugin()->edit( $release_plugin, array(), null, 'release_asset', false, $attempts );
		self::assertNull( $edit_release['package_source']['deployed_commit'] );
	}

	/** @return array<string, array{string}> */
	public static function needs_attention_outcomes(): array {
		return array(
			'interrupted'                => array( DeploymentOutcome::CODE_INTERRUPTED ),
			'restoration uncertain'      => array( DeploymentOutcome::CODE_RESTORATION_UNCERTAIN ),
			'maintenance remaining'      => array( DeploymentOutcome::CODE_MAINTENANCE_REMAINING ),
			'installed version mismatch' => array( DeploymentOutcome::CODE_INSTALLED_VERSION_MISMATCH ),
			'activation state changed'   => array( DeploymentOutcome::CODE_ACTIVATION_STATE_CHANGED ),
			'persistence uncertain'      => array( DeploymentOutcome::CODE_PERSISTENCE_UNCERTAIN ),
		);
	}

	#[DataProvider( 'needs_attention_outcomes' )]
	public function test_needs_attention_outcome_never_rolls_back_stored_branch( string $outcome_code ): void {
		$plugin              = $this->plugin( branch: 'main' );
		$plugins             = new BranchChangeSavePluginRepository( $plugin );
		$coordinator         = new BranchChangeSaveCoordinator();
		$coordinator->result = array(
			'status'         => 'failed',
			'correlation_id' => str_repeat( '7', 32 ),
			'outcome_code'   => $outcome_code,
		);
		$dashboard           = $this->dashboard( $coordinator, $plugin, plugins: $plugins );

		$result = $dashboard->post_package_operation(
			'edit-plugin',
			$this->edit_input( 'plugin', array( 'branch' => 'develop' ) )
		);

		self::assertFalse( $result );
		self::assertSame( 1, $coordinator->calls );
		self::assertSame( 1, $plugins->edit_calls, 'NEEDS_ATTENTION outcomes must not invoke rollback.' );
		self::assertSame( 'develop', $plugin->get_branch(), 'Stored branch must stay on the attempted branch for operator reconciliation.' );
		self::assertStringContainsString( str_repeat( '7', 32 ), $dashboard->messages[0]['message'] );
		self::assertStringNotContainsString( 'could not restore the previous stored branch', $dashboard->messages[0]['message'] );
	}

	public function test_left_running_storage_failure_never_rolls_back_stored_branch(): void {
		$plugin               = $this->plugin( branch: 'main' );
		$plugins              = new BranchChangeSavePluginRepository( $plugin );
		$coordinator          = new BranchChangeSaveCoordinator();
		$coordinator->failure = DeploymentStorageFailure::left_running(
			array(
				'id'             => 14,
				'correlation_id' => str_repeat( '8', 32 ),
				'state'          => 'running',
				'package_type'   => 'plugin',
				'package_slug'   => 'example',
			)
		);
		$dashboard            = $this->dashboard( $coordinator, $plugin, plugins: $plugins );

		$this->start_log_capture();
		try {
			$result = $dashboard->post_package_operation(
				'edit-plugin',
				$this->edit_input( 'plugin', array( 'branch' => 'develop' ) )
			);
			$lines  = $this->captured_log_lines();
		} finally {
			$this->stop_log_capture();
		}

		self::assertFalse( $result );
		self::assertSame( 1, $plugins->edit_calls, 'left_running failure must not roll back stored branch.' );
		self::assertSame( 'develop', $plugin->get_branch() );
		$skipped = array_values( array_filter( $lines, static fn ( string $line ): bool => str_contains( $line, 'branch_change_rollback_skipped_uncertain' ) ) );
		self::assertCount( 1, $skipped );
		self::assertStringContainsString( str_repeat( '8', 32 ), $skipped[0] );
	}

	public function test_uncertain_exception_thrown_from_deploy_preserves_branch_and_logs_skipped_event(): void {
		$cases = array(
			'activity listener runtime exception' => new \RuntimeException( 'Activity listener failed after install.' ),
			'storage inconsistent after deploy'   => DeploymentStorageFailure::inconsistent(),
		);
		foreach ( $cases as $label => $thrown ) {
			$plugin               = $this->plugin( branch: 'main' );
			$plugins              = new BranchChangeSavePluginRepository( $plugin );
			$coordinator          = new BranchChangeSaveCoordinator();
			$coordinator->failure = $thrown;
			$dashboard            = $this->dashboard( $coordinator, $plugin, plugins: $plugins );

			$this->start_log_capture();
			try {
				$result = $dashboard->post_package_operation(
					'edit-plugin',
					$this->edit_input( 'plugin', array( 'branch' => 'develop' ) )
				);
				$lines  = $this->captured_log_lines();
			} finally {
				$this->stop_log_capture();
			}

			self::assertFalse( $result, $label );
			self::assertSame( 1, $plugins->edit_calls, $label . ': uncertain throw from execute_manual must not roll back.' );
			self::assertSame( 'develop', $plugin->get_branch(), $label . ': stored branch must stay on attempted branch.' );
			$skipped = array_values( array_filter( $lines, static fn ( string $line ): bool => str_contains( $line, 'branch_change_rollback_skipped_uncertain' ) ) );
			self::assertCount( 1, $skipped, $label . ': must log branch_change_rollback_skipped_uncertain.' );
		}
	}

	public function test_allowlisted_pre_mutation_check_failure_from_deploy_still_rolls_back(): void {
		$plugin               = $this->plugin( branch: 'main' );
		$plugins              = new BranchChangeSavePluginRepository( $plugin );
		$coordinator          = new BranchChangeSaveCoordinator();
		$coordinator->failure = new DeploymentCheckFailure(
			DeploymentOutcome::CODE_DEPLOYMENT_SNAPSHOT_CHANGED,
			'The managed package changed after this form was opened.'
		);
		$dashboard            = $this->dashboard( $coordinator, $plugin, plugins: $plugins );

		$this->start_log_capture();
		try {
			$result = $dashboard->post_package_operation(
				'edit-plugin',
				$this->edit_input( 'plugin', array( 'branch' => 'develop' ) )
			);
			$lines  = $this->captured_log_lines();
		} finally {
			$this->stop_log_capture();
		}

		self::assertFalse( $result );
		self::assertSame( 2, $plugins->edit_calls, 'Pre-mutation DeploymentCheckFailure must roll back.' );
		self::assertSame( 'main', $plugin->get_branch() );
		self::assertSame( 'ran_booster_refused_deployment_snapshot_changed', $dashboard->messages[0]['code'] );
		self::assertTrue(
			array() !== array_filter( $lines, static fn ( string $line ): bool => str_contains( $line, 'branch_change_rollback_restored' ) ),
			'Successful rollback after DeploymentCheckFailure must be logged.'
		);
	}

	public function test_post_admission_allowlisted_throw_from_deploy_never_rolls_back_stored_branch(): void {
		$cases = array(
			'post-admission check failure'      => new DeploymentCheckFailure(
				DeploymentOutcome::CODE_DEPLOYMENT_SNAPSHOT_CHANGED,
				'The managed package changed after this form was opened.'
			),
			'post-admission credential ref'     => new CredentialShapedRef(),
			'post-admission storage contention' => DeploymentStorageFailure::contention(
				array(
					'id'             => 19,
					'correlation_id' => str_repeat( '5', 32 ),
					'state'          => 'running',
					'package_type'   => 'plugin',
					'package_slug'   => 'example',
				)
			),
		);
		foreach ( $cases as $label => $thrown ) {
			$plugin                = $this->plugin( branch: 'main' );
			$plugins               = new BranchChangeSavePluginRepository( $plugin );
			$coordinator           = new BranchChangeSaveCoordinator();
			$coordinator->admitted = true;
			$coordinator->failure  = $thrown;
			$dashboard             = $this->dashboard( $coordinator, $plugin, plugins: $plugins );

			$this->start_log_capture();
			try {
				$result = $dashboard->post_package_operation(
					'edit-plugin',
					$this->edit_input( 'plugin', array( 'branch' => 'develop' ) )
				);
				$lines  = $this->captured_log_lines();
			} finally {
				$this->stop_log_capture();
			}

			self::assertFalse( $result, $label );
			self::assertSame( 1, $plugins->edit_calls, $label . ': post-admission throw must not roll back.' );
			self::assertSame( 'develop', $plugin->get_branch(), $label . ': stored branch must stay on attempted branch.' );
			$skipped = array_values( array_filter( $lines, static fn ( string $line ): bool => str_contains( $line, 'branch_change_rollback_skipped_uncertain' ) ) );
			self::assertCount( 1, $skipped, $label . ': must log branch_change_rollback_skipped_uncertain.' );
		}
	}

	public function test_lock_release_failure_after_committed_edit_restores_stored_branch(): void {
		foreach ( array( false, true ) as $throw_on_release ) {
			$plugin      = $this->plugin( branch: 'main' );
			$plugins     = new BranchChangeSavePluginRepository( $plugin );
			$lock        = new BranchChangeSaveUpdaterLock();
			$coordinator = new BranchChangeSaveCoordinator();
			if ( $throw_on_release ) {
				$lock->release_exception = new \RuntimeException( 'lock store unavailable' );
			} else {
				$lock->fail_release = true;
			}
			$dashboard = $this->dashboard( $coordinator, $plugin, plugins: $plugins, lock: $lock );

			$this->start_log_capture();
			try {
				$result = $dashboard->post_package_operation(
					'edit-plugin',
					$this->edit_input( 'plugin', array( 'branch' => 'develop' ) )
				);
				$lines  = $this->captured_log_lines();
			} finally {
				$this->stop_log_capture();
			}

			self::assertFalse( $result );
			self::assertSame( 0, $coordinator->calls, 'Deploy must not run when lock release fails.' );
			self::assertSame( 2, $plugins->edit_calls, 'Committed edit must be rolled back after lock release failure.' );
			self::assertSame( 'main', $plugin->get_branch() );
			self::assertTrue(
				array() !== array_filter( $lines, static fn ( string $line ): bool => str_contains( $line, 'branch_change_rollback_restored' ) ),
				'Successful rollback after lock-release failure must be logged.'
			);
		}
	}

	public function test_rollback_failure_preserves_original_outcome_correlation_id_and_logs_event(): void {
		$correlation         = str_repeat( 'f', 32 );
		$plugin              = $this->plugin( branch: 'main' );
		$plugins             = new BranchChangeSavePluginRepository( $plugin );
		$plugins->on_edit    = static function ( int $call ): ?PackageMutationResult {
			return 2 === $call
				? PackageMutationResult::failed( PackageStorageOperation::UPDATE, 'ran_booster_storage_write_failed', 'Storage unavailable.' )
				: null;
		};
		$coordinator         = new BranchChangeSaveCoordinator();
		$coordinator->result = array(
			'status'         => 'failed',
			'correlation_id' => $correlation,
			'outcome_code'   => DeploymentOutcome::CODE_ARCHIVE_DOWNLOAD_FAILED,
		);
		$dashboard           = $this->dashboard( $coordinator, $plugin, plugins: $plugins );

		$this->start_log_capture();
		try {
			$result = $dashboard->post_package_operation(
				'edit-plugin',
				$this->edit_input( 'plugin', array( 'branch' => 'develop' ) )
			);
			$lines  = $this->captured_log_lines();
		} finally {
			$this->stop_log_capture();
		}

		self::assertFalse( $result );
		self::assertSame( 'develop', $plugin->get_branch() );
		self::assertSame( 'package_update_failed', $dashboard->messages[0]['feedback'] );
		self::assertStringContainsString( $correlation, $dashboard->messages[0]['message'] );
		self::assertStringContainsString( 'Booster could not restore the previous stored branch automatically.', $dashboard->messages[0]['message'] );
		$rollback_lines = array_values( array_filter( $lines, static fn ( string $line ): bool => str_contains( $line, 'branch_change_rollback_failed' ) ) );
		self::assertCount( 1, $rollback_lines );
		self::assertStringContainsString( $correlation, $rollback_lines[0] );
	}

	public function test_rollback_cas_conflict_logs_skipped_event_without_clobbering(): void {
		$correlation         = str_repeat( '9', 32 );
		$plugin              = $this->plugin( branch: 'main' );
		$plugins             = new BranchChangeSavePluginRepository( $plugin );
		$plugins->on_edit    = static function ( int $call ): ?PackageMutationResult {
			return 2 === $call
				? PackageMutationResult::conflict( PackageStorageOperation::UPDATE, 'ran_booster_storage_revision_conflict', 'Concurrent edit.' )
				: null;
		};
		$coordinator         = new BranchChangeSaveCoordinator();
		$coordinator->result = array(
			'status'         => 'failed',
			'correlation_id' => $correlation,
			'outcome_code'   => DeploymentOutcome::CODE_PROVIDER_FAILED,
		);
		$dashboard           = $this->dashboard( $coordinator, $plugin, plugins: $plugins );

		$this->start_log_capture();
		try {
			$result = $dashboard->post_package_operation(
				'edit-plugin',
				$this->edit_input( 'plugin', array( 'branch' => 'develop' ) )
			);
			$lines  = $this->captured_log_lines();
		} finally {
			$this->stop_log_capture();
		}

		self::assertFalse( $result );
		self::assertStringContainsString( $correlation, $dashboard->messages[0]['message'] );
		self::assertStringNotContainsString( 'could not restore the previous stored branch', $dashboard->messages[0]['message'] );
		$conflict_lines = array_values( array_filter( $lines, static fn ( string $line ): bool => str_contains( $line, 'branch_change_rollback_skipped_conflict' ) ) );
		self::assertCount( 1, $conflict_lines );
		self::assertStringContainsString( $correlation, $conflict_lines[0] );
	}

	public function test_disabled_branch_change_refuses_before_provider_and_blank_branch_checks_default(): void {
		// Explicit changed branch under Disabled: 0 provider calls, 0 DB edits, 0 deploys.
		$provider    = new BranchChangeSaveProvider( default_branch: 'main' );
		$providers   = new ProviderRegistry( array( $provider ) );
		$plugin      = $this->plugin( branch: 'main' );
		$plugins     = new BranchChangeSavePluginRepository( $plugin );
		$coordinator = new BranchChangeSaveCoordinator();
		$dashboard   = $this->dashboard( $coordinator, $plugin, plugins: $plugins );
		$controller  = new PackageAdminController(
			operations: $this->service( $plugins, new BranchChangeSaveThemeRepository( $this->theme() ), $coordinator ),
			repositories: new PackageRepositoryRequestResolver( $providers ),
			plugins: $plugins,
			themes: new BranchChangeSaveThemeRepository( $this->theme() ),
			providers: $providers
		);

		$result = $controller->manage(
			$dashboard,
			'edit-plugin',
			$this->edit_input(
				'plugin',
				array(
					'branch'            => 'develop',
					'deployment_policy' => DeploymentPolicy::DISABLED->value,
				)
			),
			true
		);

		self::assertFalse( $result );
		self::assertSame( 400, $GLOBALS['ran_booster_test_status_header'] );
		self::assertSame( 0, $provider->lookups );
		self::assertSame( 0, $plugins->edit_calls );
		self::assertSame( 0, $coordinator->calls );
		self::assertSame( 'main', $plugin->get_branch() );
		self::assertSame( 'ran_booster_branch_change_updates_disabled', $dashboard->messages[0]['code'] );
		self::assertStringContainsString( 'Updates are set to Disabled', $dashboard->messages[0]['message'] );

		// Blank branch under Disabled when default ('main') differs from stored ('develop'): resolves default, then refuses.
		$provider_blank  = new BranchChangeSaveProvider( default_branch: 'main' );
		$providers_blank = new ProviderRegistry( array( $provider_blank ) );
		$plugin_blank    = $this->plugin( branch: 'develop' );
		$plugins_blank   = new BranchChangeSavePluginRepository( $plugin_blank );
		$coord_blank     = new BranchChangeSaveCoordinator();
		$dash_blank      = $this->dashboard( $coord_blank, $plugin_blank, plugins: $plugins_blank );
		$ctrl_blank      = new PackageAdminController(
			operations: $this->service( $plugins_blank, new BranchChangeSaveThemeRepository( $this->theme() ), $coord_blank ),
			repositories: new PackageRepositoryRequestResolver( $providers_blank ),
			plugins: $plugins_blank,
			themes: new BranchChangeSaveThemeRepository( $this->theme() ),
			providers: $providers_blank
		);

		$blank_result = $ctrl_blank->manage(
			$dash_blank,
			'edit-plugin',
			$this->edit_input(
				'plugin',
				array(
					'branch'            => '',
					'expected_branch'   => 'develop',
					'deployment_policy' => DeploymentPolicy::DISABLED->value,
				)
			),
			true
		);

		self::assertFalse( $blank_result );
		self::assertSame( 1, $provider_blank->lookups );
		self::assertSame( 0, $plugins_blank->edit_calls );
		self::assertSame( 0, $coord_blank->calls );
		self::assertSame( 'develop', $plugin_blank->get_branch() );
		self::assertSame( 'ran_booster_branch_change_updates_disabled', $dash_blank->messages[0]['code'] );
	}

	public function test_preview_summary_and_edit_view_render_accurate_copy_when_blocked(): void {
		self::assertStringContainsString(
			'Updates are set to Disabled',
			PackagePagePresenter::branch_change_preview_summary( 'develop', 'main', 'a1b2c3d', 'disabled' )
		);
		self::assertStringContainsString(
			'Branch updates are paused by a site setting',
			PackagePagePresenter::branch_change_preview_summary( 'develop', 'main', 'a1b2c3d', 'paused' )
		);
		self::assertStringContainsString(
			'version-controlled working copy',
			PackagePagePresenter::branch_change_preview_summary( 'develop', 'main', 'a1b2c3d', 'working_copy' )
		);

		$presenter = PackagePagePresenter::plugin();
		$_POST     = array( 'ran_booster' => array( 'branch' => 'develop' ) );

		$disabled_pkg = $this->plugin( branch: 'main' );
		$disabled_pkg->set_deployment_policy( DeploymentPolicy::DISABLED );
		$html_disabled = $this->render_edit_view( $presenter, $disabled_pkg, 'a1b2c3d' );
		self::assertStringContainsString( 'Updates are set to Disabled', $html_disabled );
		self::assertStringNotContainsString( 'Saving installs the develop branch now', $html_disabled );
		self::assertStringContainsString( 'data-ran-booster-branch-change-warning hidden>', $html_disabled );

		$paused_pkg  = $this->plugin( branch: 'main' );
		$html_paused = $this->render_edit_view( $presenter, $paused_pkg, 'a1b2c3d', paused: true );
		self::assertStringContainsString( 'Branch updates are paused by a site setting', $html_paused );
		self::assertStringNotContainsString( 'Saving installs the develop branch now', $html_paused );
		self::assertStringContainsString( 'data-ran-booster-branch-paused="1"', $html_paused );
		self::assertStringContainsString( 'data-ran-booster-branch-change-warning hidden>', $html_paused );

		$wc_pkg  = $this->plugin( branch: 'main' );
		$html_wc = $this->render_edit_view( $presenter, $wc_pkg, 'a1b2c3d', working_copy: true );
		self::assertStringContainsString( 'version-controlled working copy', $html_wc );
		self::assertStringNotContainsString( 'Saving installs the develop branch now', $html_wc );
		self::assertStringContainsString( 'data-ran-booster-branch-working-copy="1"', $html_wc );
		self::assertStringContainsString( 'data-ran-booster-branch-change-warning hidden>', $html_wc );
	}

	public function test_preview_summary_copy_and_edit_view_rendering(): void {
		self::assertSame(
			'Saving installs the develop branch now, replacing main @ a1b2c3d.',
			PackagePagePresenter::branch_change_preview_summary( 'develop', 'main', 'a1b2c3d' )
		);
		self::assertSame(
			'Saving installs the develop branch now, replacing main.',
			PackagePagePresenter::branch_change_preview_summary( 'develop', 'main', null )
		);
		self::assertSame(
			"Saving installs the repository's default branch now, replacing main @ a1b2c3d.",
			PackagePagePresenter::branch_change_preview_summary( '', 'main', 'a1b2c3d' )
		);
		self::assertSame(
			"Saving installs the repository's default branch now, replacing main.",
			PackagePagePresenter::branch_change_preview_summary( '', 'main', null )
		);

		foreach ( array( PackagePagePresenter::plugin(), PackagePagePresenter::theme() ) as $presenter ) {
			$package = 'plugin' === $presenter->get_type() ? $this->plugin( branch: 'main' ) : $this->theme( branch: 'main' );

			// Initial GET (unchanged branch): preview is present but hidden, carrying saved branch + deployed commit.
			$_POST       = array();
			$html_hidden = $this->render_edit_view( $presenter, $package, 'a1b2c3d' );
			self::assertStringContainsString( 'id="ran-booster-branch-change-preview"', $html_hidden );
			self::assertStringContainsString( 'data-ran-booster-saved-branch="main"', $html_hidden );
			self::assertStringContainsString( 'data-ran-booster-deployed-commit="a1b2c3d"', $html_hidden );
			self::assertMatchesRegularExpression( '/<div id="ran-booster-branch-change-preview"[^>]*\bhidden\b[^>]*data-ran-booster-ui-notice-intent="info"[^>]*>/', $html_hidden );
			self::assertStringContainsString( 'Booster can&#039;t tell whether this is newer than what&#039;s installed until it downloads the branch.', $html_hidden );
			self::assertStringContainsString( 'Installs immediately. Changing the branch or subdirectory replaces the code, but it cannot roll back database changes. If this matters, have a recent database backup ready.', $html_hidden );
			self::assertStringContainsString( 'data-ran-booster-saved-subdirectory=""', $html_hidden );
			self::assertStringContainsString( 'data-ran-booster-subdirectory-change-warning hidden>Changing the branch or subdirectory replaces the code, but it cannot roll back database changes. If this matters, have a recent database backup ready.', $html_hidden );

			// Failed POST repopulating a changed branch: visible immediately with exact preview sentence.
			$_POST        = array( 'ran_booster' => array( 'branch' => 'develop' ) );
			$html_visible = $this->render_edit_view( $presenter, $package, 'a1b2c3d' );
			self::assertMatchesRegularExpression( '/<div id="ran-booster-branch-change-preview"[^>]*data-ran-booster-ui-notice-intent="info"[^>]*>/', $html_visible );
			self::assertDoesNotMatchRegularExpression( '/<div id="ran-booster-branch-change-preview"[^>]*\bhidden\b[^>]*>/', $html_visible );
			self::assertStringContainsString( 'Saving installs the develop branch now, replacing main @ a1b2c3d.', $html_visible );
			self::assertStringContainsString( 'data-ran-booster-subdirectory-change-warning hidden>', $html_visible );

			// Without recorded commit: clean fallback without "@".
			$html_no_commit = $this->render_edit_view( $presenter, $package, null );
			self::assertStringContainsString( 'Saving installs the develop branch now, replacing main.', $html_no_commit );
			self::assertStringNotContainsString( 'replacing main @', $html_no_commit );

			// Releases package: preview does not render.
			$release_pkg = 'plugin' === $presenter->get_type() ? $this->plugin( branch: 'main' ) : $this->theme( branch: 'main' );
			$release_pkg->set_source( PackageSource::RELEASE_ASSET, 2 );
			$html_release = $this->render_edit_view( $presenter, $release_pkg, 'a1b2c3d' );
			self::assertStringNotContainsString( 'id="ran-booster-branch-change-preview"', $html_release );
		}
	}

	public function test_subdirectory_only_edit_saves_without_deploying(): void {
		$plugin      = $this->plugin( branch: 'main', subdirectory: 'packages/old' );
		$plugins     = new BranchChangeSavePluginRepository( $plugin );
		$coordinator = new BranchChangeSaveCoordinator();
		$dashboard   = $this->dashboard( $coordinator, $plugin, plugins: $plugins );

		$result = $dashboard->post_package_operation(
			'edit-plugin',
			$this->edit_input(
				'plugin',
				array(
					'subdirectory'          => 'packages/new',
					'expected_subdirectory' => 'packages/old',
				)
			)
		);

		self::assertIsString( $result );
		self::assertSame( 1, $plugins->edit_calls );
		self::assertSame( 0, $coordinator->calls, 'Subdirectory-only edits save settings without installing immediately.' );
		self::assertSame( 'packages/new', $plugin->get_subdirectory() );
	}

	public function test_subdirectory_change_preview_normalization_summary_and_edit_view_rendering(): void {
		self::assertSame( '', PackagePagePresenter::normalize_preview_subdirectory( '' ) );
		self::assertSame( '', PackagePagePresenter::normalize_preview_subdirectory( '   ' ) );
		self::assertSame( 'packages/app', PackagePagePresenter::normalize_preview_subdirectory( 'packages/app' ) );
		self::assertSame( 'packages/app', PackagePagePresenter::normalize_preview_subdirectory( '  packages/app/  ' ) );
		self::assertSame( '/', PackagePagePresenter::normalize_preview_subdirectory( '/' ) );
		self::assertSame( '/packages/app', PackagePagePresenter::normalize_preview_subdirectory( '/packages/app' ) );
		self::assertSame( '/packages/app/', PackagePagePresenter::normalize_preview_subdirectory( '/packages/app/' ) );
		self::assertSame( 'packages/app/', PackagePagePresenter::normalize_preview_subdirectory( 'packages/app//' ) );

		self::assertSame(
			'Saving updates the subdirectory to packages/app. It takes effect on the next deploy.',
			PackagePagePresenter::subdirectory_change_preview_summary( '  packages/app/  ' )
		);
		self::assertSame(
			'Saving updates the subdirectory to the repository root. It takes effect on the next deploy.',
			PackagePagePresenter::subdirectory_change_preview_summary( '   ' )
		);

		foreach ( array( PackagePagePresenter::plugin(), PackagePagePresenter::theme() ) as $presenter ) {
			$package = 'plugin' === $presenter->get_type()
				? $this->plugin( branch: 'main', subdirectory: 'packages/old' )
				: $this->theme( branch: 'main', subdirectory: 'packages/old' );

			// Unchanged GET and normalized-equivalent POST keep the preview hidden.
			$_POST       = array();
			$html_hidden = $this->render_edit_view( $presenter, $package, 'a1b2c3d' );
			self::assertStringContainsString( 'class="regular-text ran-booster-subdirectory-input"', $html_hidden );
			self::assertStringContainsString( 'data-ran-booster-saved-subdirectory="packages/old"', $html_hidden );
			self::assertMatchesRegularExpression( '/<div id="ran-booster-branch-change-preview"[^>]*\bhidden\b[^>]*data-ran-booster-ui-notice-intent="info"[^>]*>/', $html_hidden );

			$_POST                = array(
				'ran_booster' => array(
					'branch'       => 'main',
					'subdirectory' => '  packages/old/  ',
				),
			);
			$html_normalized_same = $this->render_edit_view( $presenter, $package, 'a1b2c3d' );
			self::assertMatchesRegularExpression( '/<div id="ran-booster-branch-change-preview"[^>]*\bhidden\b[^>]*data-ran-booster-ui-notice-intent="info"[^>]*>/', $html_normalized_same );

			// Subdirectory-only change (named -> named): visible, honest next-deploy copy, immediate warnings hidden.
			$_POST       = array(
				'ran_booster' => array(
					'branch'       => 'main',
					'subdirectory' => 'packages/new/',
				),
			);
			$html_subdir = $this->render_edit_view( $presenter, $package, 'a1b2c3d' );
			self::assertMatchesRegularExpression( '/<div id="ran-booster-branch-change-preview"[^>]*data-ran-booster-ui-notice-intent="info"[^>]*>/', $html_subdir );
			self::assertDoesNotMatchRegularExpression( '/<div id="ran-booster-branch-change-preview"[^>]*\bhidden\b[^>]*>/', $html_subdir );
			self::assertStringContainsString( 'Saving updates the subdirectory to packages/new. It takes effect on the next deploy.', $html_subdir );
			self::assertStringNotContainsString( 'Saving installs', $html_subdir );
			self::assertStringContainsString( 'data-ran-booster-branch-change-warning hidden>', $html_subdir );
			self::assertStringContainsString( 'data-ran-booster-subdirectory-change-warning>Changing the branch or subdirectory replaces the code, but it cannot roll back database changes. If this matters, have a recent database backup ready.', $html_subdir );

			// Subdirectory-only change (named -> repository root).
			$_POST        = array(
				'ran_booster' => array(
					'branch'       => 'main',
					'subdirectory' => '   ',
				),
			);
			$html_to_root = $this->render_edit_view( $presenter, $package, 'a1b2c3d' );
			self::assertMatchesRegularExpression( '/<div id="ran-booster-branch-change-preview"[^>]*data-ran-booster-ui-notice-intent="info"[^>]*>/', $html_to_root );
			self::assertDoesNotMatchRegularExpression( '/<div id="ran-booster-branch-change-preview"[^>]*\bhidden\b[^>]*>/', $html_to_root );
			self::assertStringContainsString( 'Saving updates the subdirectory to the repository root. It takes effect on the next deploy.', $html_to_root );
			self::assertStringContainsString( 'data-ran-booster-subdirectory-change-warning>', $html_to_root );

			// Both branch and subdirectory changed: installs immediately, hides subdirectory-only warning.
			$_POST     = array(
				'ran_booster' => array(
					'branch'       => 'develop',
					'subdirectory' => 'packages/new',
				),
			);
			$html_both = $this->render_edit_view( $presenter, $package, 'a1b2c3d' );
			self::assertMatchesRegularExpression( '/<div id="ran-booster-branch-change-preview"[^>]*data-ran-booster-ui-notice-intent="info"[^>]*>/', $html_both );
			self::assertDoesNotMatchRegularExpression( '/<div id="ran-booster-branch-change-preview"[^>]*\bhidden\b[^>]*>/', $html_both );
			self::assertStringContainsString( 'Saving installs the develop branch now, replacing main @ a1b2c3d.', $html_both );
			self::assertStringContainsString( 'data-ran-booster-branch-change-warning>Installs immediately. Changing the branch or subdirectory replaces the code, but it cannot roll back database changes. If this matters, have a recent database backup ready.', $html_both );
			self::assertStringContainsString( 'data-ran-booster-subdirectory-change-warning hidden>', $html_both );

			// Both changed while blocked (Disabled): blocked summary shown, all warnings hidden.
			$disabled_pkg = 'plugin' === $presenter->get_type()
				? $this->plugin( branch: 'main', subdirectory: 'packages/old' )
				: $this->theme( branch: 'main', subdirectory: 'packages/old' );
			$disabled_pkg->set_deployment_policy( DeploymentPolicy::DISABLED );
			$html_both_blocked = $this->render_edit_view( $presenter, $disabled_pkg, 'a1b2c3d' );
			self::assertStringContainsString( 'Updates are set to Disabled', $html_both_blocked );
			self::assertStringContainsString( 'data-ran-booster-branch-change-warning hidden>', $html_both_blocked );
			self::assertStringContainsString( 'data-ran-booster-subdirectory-change-warning hidden>', $html_both_blocked );

			// Subdirectory-only change while Disabled, paused, or working copy still shows honest next-deploy preview.
			$_POST                = array(
				'ran_booster' => array(
					'branch'       => 'main',
					'subdirectory' => 'packages/new',
				),
			);
			$html_subdir_disabled = $this->render_edit_view( $presenter, $disabled_pkg, 'a1b2c3d' );
			self::assertStringContainsString( 'Saving updates the subdirectory to packages/new. It takes effect on the next deploy.', $html_subdir_disabled );
			self::assertStringContainsString( 'data-ran-booster-subdirectory-change-warning>', $html_subdir_disabled );
			$html_subdir_paused = $this->render_edit_view( $presenter, $package, 'a1b2c3d', paused: true );
			self::assertStringContainsString( 'Saving updates the subdirectory to packages/new. It takes effect on the next deploy.', $html_subdir_paused );
			$html_subdir_working = $this->render_edit_view( $presenter, $package, 'a1b2c3d', working_copy: true );
			self::assertStringContainsString( 'Saving updates the subdirectory to packages/new. It takes effect on the next deploy.', $html_subdir_working );

			// Invalid leading slash never matches root; HTML-like values are escaped.
			$root_pkg = 'plugin' === $presenter->get_type()
				? $this->plugin( branch: 'main', subdirectory: null )
				: $this->theme( branch: 'main', subdirectory: null );
			$_POST    = array(
				'ran_booster' => array(
					'branch'       => 'main',
					'subdirectory' => '/',
				),
			);
			self::assertStringContainsString(
				'Saving updates the subdirectory to /. It takes effect on the next deploy.',
				$this->render_edit_view( $presenter, $root_pkg, 'a1b2c3d' )
			);
			$_POST        = array(
				'ran_booster' => array(
					'branch'       => 'main',
					'subdirectory' => 'a & b',
				),
			);
			$html_escaped = $this->render_edit_view( $presenter, $root_pkg, 'a1b2c3d' );
			self::assertStringContainsString(
				'Saving updates the subdirectory to a &amp; b. It takes effect on the next deploy.',
				$html_escaped
			);
			self::assertStringNotContainsString(
				'Saving updates the subdirectory to a & b.',
				$html_escaped
			);

			// Provider unavailable ($branch_read_only) suppresses the preview even on changed POST.
			$_POST            = array(
				'ran_booster' => array(
					'branch'       => 'develop',
					'subdirectory' => 'packages/new',
				),
			);
			$html_unavailable = $this->render_edit_view( $presenter, $package, 'a1b2c3d', provider_available: false );
			self::assertStringNotContainsString( 'id="ran-booster-branch-change-preview"', $html_unavailable );
		}
	}

	/**
	 * @param 'plugin'|'theme' $type
	 * @param array<string, mixed> $overrides
	 * @return array<string, mixed>
	 */
	private function edit_input( string $type, array $overrides = array() ): array {
		return array_merge(
			array(
				'plugin' === $type ? 'file' : 'stylesheet' => 'plugin' === $type ? 'example/example.php' : 'example',
				'provider'                                 => 'gh',
				'provider_repository_id'                   => 'R_example',
				'provider_repository_identity_source'      => 'resolved',
				'repository'                               => 'owner/example',
				'branch'                                   => 'main',
				'credential_id'                            => '',
				'subdirectory'                             => '',
				'private'                                  => '0',
				'deployment_policy'                        => DeploymentPolicy::MANUAL->value,
				'expected_provider'                        => 'gh',
				'expected_provider_repository_id'          => 'R_example',
				'expected_repository'                      => 'owner/example',
				'expected_branch'                          => 'main',
				'expected_credential_id'                   => '',
				'expected_subdirectory'                    => '',
				'expected_private'                         => '0',
				'expected_package_slug'                    => 'example',
				'expected_deployment_policy'               => DeploymentPolicy::MANUAL->value,
				'expected_source'                          => PackageSource::BRANCH->value,
				'expected_adoption_token'                  => self::ADOPTION_TOKEN,
				'expected_source_revision'                 => '1',
			),
			$overrides
		);
	}

	private function plugin(
		string $file = 'example/example.php',
		string $provider_repo_id = 'R_example',
		string $branch = 'main',
		string $credential_id = '',
		?string $subdirectory = null
	): Plugin {
		$plugin = Plugin::from_wp_array(
			$file,
			array(
				'Name'        => 'Example Plugin',
				'PluginURI'   => '',
				'Version'     => '1.0.0',
				'Description' => '',
				'Author'      => '',
				'AuthorURI'   => '',
				'TextDomain'  => '',
				'DomainPath'  => '',
				'Title'       => 'Example Plugin',
				'AuthorName'  => '',
				'Network'     => false,
			)
		);
		$plugin->set_repository( new ManagedRepository( 'gh', 'owner/example', $provider_repo_id, $branch, '' !== $credential_id, '' === $credential_id ? null : $credential_id ) );
		$plugin->set_subdirectory( $subdirectory );
		$plugin->set_deployment_policy( DeploymentPolicy::MANUAL );
		$plugin->set_source( PackageSource::BRANCH, 1 );
		$plugin->set_adoption_token( self::ADOPTION_TOKEN );
		return $plugin;
	}

	private function theme(
		string $stylesheet = 'example',
		string $provider_repo_id = 'R_example',
		string $branch = 'main',
		?string $subdirectory = null
	): Theme {
		$theme = new BranchChangeSaveTheme( $stylesheet );
		$theme->set_repository( new ManagedRepository( 'gh', 'owner/example', $provider_repo_id, $branch ) );
		$theme->set_subdirectory( $subdirectory );
		$theme->set_deployment_policy( DeploymentPolicy::MANUAL );
		$theme->set_source( PackageSource::BRANCH, 1 );
		$theme->set_adoption_token( self::ADOPTION_TOKEN );
		return $theme;
	}

	private function service(
		BranchChangeSavePluginRepository $plugins,
		BranchChangeSaveThemeRepository $themes,
		DeploymentCoordinator $coordinator,
		?WordPressUpdaterLock $lock = null
	): PackageOperationService {
		$lock          ??= new BranchChangeSaveUpdaterLock();
		$removal_gateway = $this->createMock( PackageRemovalGateway::class );
		$database_stub   = $this->createStub( Database::class );
		$source_database = new RepositorySourceGuardDatabase();
		foreach ( array(
			1 => $plugins->package,
			2 => $themes->package,
		) as $type => $package ) {
			if ( null !== $package->get_provider_code() && null !== $package->get_provider_repository_id() ) {
				$source_database->rows[] = (object) array(
					'type'                   => $type,
					'package'                => $package->get_identifier(),
					'provider'               => $package->get_provider_code(),
					'provider_repository_id' => $package->get_provider_repository_id(),
					'source'                 => $package->get_source()->value,
				);
			}
		}
		$removals = new PackageRemovalService(
			$plugins,
			$themes,
			$removal_gateway,
			new DeploymentAttemptRepository( new AttemptRepositoryDatabase(), 'wp_ran_booster_deployment_attempts', database_lifecycle: $database_stub ),
			$lock
		);
		return new PackageOperationService(
			$plugins,
			$themes,
			$coordinator,
			$removals,
			$lock,
			new RepositorySourceGuard( $source_database, $database_stub )
		);
	}

	private function dashboard(
		DeploymentCoordinator $coordinator,
		?Plugin $plugin = null,
		?Theme $theme = null,
		?BranchChangeSavePluginRepository $plugins = null,
		?BranchChangeSaveThemeRepository $themes = null,
		?WordPressUpdaterLock $lock = null,
		?ActivityStore $activity_store = null
	): Dashboard {
		$plugins ??= new BranchChangeSavePluginRepository( $plugin ?? $this->plugin() );
		$themes  ??= new BranchChangeSaveThemeRepository( $theme ?? $this->theme() );
		$service   = $this->service( $plugins, $themes, $coordinator, $lock );

		return new Dashboard(
			new Database(),
			$plugins,
			new Booster(),
			$themes,
			( new \ReflectionClass( ProviderSettingsPresenter::class ) )->newInstanceWithoutConstructor(),
			( new \ReflectionClass( TroubleshootingService::class ) )->newInstanceWithoutConstructor(),
			package_operations: $service,
			activity: $activity_store
		);
	}

	/** @return array<string, string> */
	private function redirect_query( string $url ): array {
		$query = parse_url( $url, PHP_URL_QUERY ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- No WordPress runtime is available in this unit test.
		self::assertIsString( $query );
		$parsed = array();
		parse_str( $query, $parsed );
		$string_query = array();
		foreach ( $parsed as $key => $value ) {
			if ( is_string( $key ) && is_string( $value ) ) {
				$string_query[ $key ] = $value;
			}
		}
		return $string_query;
	}

	private function render_edit_view(
		PackagePagePresenter $package_view,
		Package $package,
		?string $deployed_commit,
		bool $working_copy = false,
		bool $paused = false,
		bool $provider_available = true,
		?Dashboard $dashboard = null
	): string {
		$package_provider_settings = array(
			'default_provider' => 'gh',
			'providers'        => array(
				array(
					'code'                       => 'gh',
					'label'                      => 'GitHub',
					'owner_label'                => 'Owner',
					'repository_url_base'        => 'https://github.com/',
					'credentials_url'            => 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh',
					'available'                  => $provider_available,
					'browse'                     => true,
					'credentialed_public_browse' => true,
					'provider_default_public_lookup_profile' => true,
					'deploy'                     => true,
					'webhooks'                   => true,
					'default_credential_id'      => '',
					'public_lookup'              => null,
					'credential_profiles'        => array(),
				),
			),
		);
		$package_source            = array(
			'choices'           => array(
				'branch'        => array(
					'key'         => 'branch',
					'heading'     => 'Branch',
					'description' => 'Deploy the saved branch, manually or on Push-to-Deploy.',
					'url'         => 'https://example.test/wp-admin/admin.php?page=' . $package_view->get_page_slug() . '&source_view=branch',
					'disabled'    => false,
					'hydrated'    => true,
				),
				'release_asset' => array(
					'key'         => 'release_asset',
					'heading'     => 'Releases',
					'description' => 'Deploy published releases.',
					'url'         => 'https://example.test/wp-admin/admin.php?page=' . $package_view->get_page_slug() . '&source_view=release_asset',
					'disabled'    => false,
					'hydrated'    => true,
				),
			),
			'advanced_sections' => array(),
			'advanced_summary'  => 'Branch · main',
			'selected'          => $package->get_source()->value,
			'current'           => $package->get_source()->value,
			'advanced_open'     => true,
			'unavailable'       => false,
			'deployed_commit'   => $deployed_commit,
		);
		$package_working_copy      = $working_copy;
		$package_paused            = $paused;
		if ( null !== $dashboard ) {
			$submitted_package = ( new \ReflectionMethod( Dashboard::class, 'requested_package_submission' ) )->invoke( $dashboard );
		} else {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Test helper passes the submitted payload as Dashboard::render_package_page() does.
			$submitted_package = isset( $_POST['ran_booster'] ) && is_array( $_POST['ran_booster'] ) ? $_POST['ran_booster'] : null;
		}
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/edit.php';
		return (string) ob_get_clean();
	}

	private function reset_source_gate(): void {
		( new \ReflectionProperty( PackageSourceGate::class, 'logged_unreadable' ) )->setValue( null, array() );
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Test collaborator stays beside the tests that exercise it.
final class BranchChangeSaveTheme extends Theme {
	public function __construct( string $stylesheet = '' ) {
		$this->stylesheet = $stylesheet;
		$this->name       = 'Example Theme';
		$this->version    = '1.0.0';
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Test collaborator stays beside the tests that exercise it.
final class BranchChangeSaveCoordinator extends DeploymentCoordinator {
	public int $calls                      = 0;
	public ?PackageOperation $last_command = null;
	/** @var array{status: 'succeeded'|'failed', correlation_id: string, outcome_code: string} */
	public array $result        = array(
		'status'         => 'succeeded',
		'correlation_id' => '0123456789abcdef0123456789abcdef',
		'outcome_code'   => DeploymentOutcome::CODE_DEPLOYED,
	);
	public ?\Throwable $failure = null;
	public bool $admitted       = false;
	/** @var (\Closure(PackageOperation): void)|null */
	public ?\Closure $on_execute = null;

	public function __construct() {
	}

	public function last_manual_attempt_admitted(): bool {
		return $this->admitted;
	}

	/** @return array{status: 'succeeded'|'failed', correlation_id: string, outcome_code: string} */
	public function execute_manual( PackageOperation $command ): array {
		++$this->calls;
		$this->last_command = $command;
		if ( null !== $this->on_execute ) {
			( $this->on_execute )( $command );
		}
		if ( null !== $this->failure ) {
			throw $this->failure;
		}
		return $this->result;
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Test collaborator stays beside the tests that exercise it.
final class BranchChangeSavePluginRepository extends PluginRepository {
	public int $edit_calls = 0;
	/** @var (\Closure(int): ?PackageMutationResult)|null */
	public ?\Closure $on_edit = null;

	public function __construct( public Plugin $package ) {
	}

	public function booster_plugin_from_file( $file ): Plugin {
		if ( $file !== $this->package->get_identifier() ) {
			throw new PluginNotFound( (string) $file );
		}
		return $this->package;
	}

	/** @param array<string, mixed> $input */
	public function edit_plugin( $file, $input ): PackageMutationResult {
		unset( $file );
		++$this->edit_calls;
		if ( null !== $this->on_edit ) {
			$override = ( $this->on_edit )( $this->edit_calls );
			if ( null !== $override ) {
				return $override;
			}
		}
		if ( $input['repository'] instanceof ManagedRepository ) {
			$this->package->set_repository( $input['repository'] );
		}
		if ( is_string( $input['deployment_policy'] ?? null ) ) {
			$this->package->set_deployment_policy( DeploymentPolicy::from_database( $input['deployment_policy'] ) );
		}
		$this->package->set_subdirectory( is_string( $input['subdirectory'] ?? null ) ? $input['subdirectory'] : null );
		$this->package->set_source( $this->package->get_source(), $this->package->get_source_revision() + 1 );
		return PackageMutationResult::changed( PackageStorageOperation::UPDATE );
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Test collaborator stays beside the tests that exercise it.
final class BranchChangeSaveThemeRepository extends ThemeRepository {
	public int $edit_calls = 0;

	public function __construct( public Theme $package ) {
	}

	public function booster_theme_from_stylesheet( $stylesheet ): Theme {
		if ( $stylesheet !== $this->package->get_identifier() ) {
			throw new ThemeNotFound( (string) $stylesheet );
		}
		return $this->package;
	}

	/** @param array<string, mixed> $input */
	public function edit_theme( $stylesheet, $input ): PackageMutationResult {
		unset( $stylesheet );
		++$this->edit_calls;
		if ( $input['repository'] instanceof ManagedRepository ) {
			$this->package->set_repository( $input['repository'] );
		}
		if ( is_string( $input['deployment_policy'] ?? null ) ) {
			$this->package->set_deployment_policy( DeploymentPolicy::from_database( $input['deployment_policy'] ) );
		}
		$this->package->set_subdirectory( is_string( $input['subdirectory'] ?? null ) ? $input['subdirectory'] : null );
		$this->package->set_source( $this->package->get_source(), $this->package->get_source_revision() + 1 );
		return PackageMutationResult::changed( PackageStorageOperation::UPDATE );
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Test collaborator stays beside the tests that exercise it.
final class BranchChangeSaveUpdaterLock extends WordPressUpdaterLock {
	public bool $occupied                 = false;
	public bool $fail_release             = false;
	public ?\Throwable $release_exception = null;

	public function __construct() {
	}

	public function acquire( string $owner_operation = WordPressUpdaterLock::DEFAULT_OPERATION ): string {
		unset( $owner_operation );
		if ( $this->occupied ) {
			throw new \RuntimeException( 'The WordPress updater is already running.' );
		}
		return 'branch-change-lock';
	}

	public function release( string $token ): bool {
		if ( null !== $this->release_exception ) {
			throw $this->release_exception;
		}
		if ( $this->fail_release ) {
			return false;
		}
		return 'branch-change-lock' === $token;
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Test collaborator stays beside the tests that exercise it.
final class BranchChangeSaveProvider implements RepositoryProvider {
	public int $lookups = 0;

	public function __construct(
		private string $default_branch = 'main',
		private ?\Throwable $fail_archive = null
	) {
	}

	public function get_metadata(): ProviderMetadata {
		return new ProviderMetadata(
			ProviderCode::parse( 'gh' ),
			'GitHub',
			'https://github.com/',
			'Owner',
			archive_api_version: 2
		);
	}

	public function get_provider_diagnostics(): ProviderDiagnostics {
		return new class() implements ProviderDiagnostics {
			public function diagnose( ProviderDiagnosticRequest $request ): array {
				unset( $request );
				return array();
			}
		};
	}

	public function resolve_repository( RepositoryLookupRequest $request ): RepositoryDescriptor {
		++$this->lookups;
		return new RepositoryDescriptor(
			ProviderCode::parse( 'gh' ),
			$request->locator,
			'example',
			'R_example',
			false,
			$this->default_branch,
			$request->credential_id
		);
	}

	public function prepare_archive( ArchiveRequest $request ): PreparedArchive {
		unset( $request );
		if ( null !== $this->fail_archive ) {
			throw $this->fail_archive;
		}
		return new class() implements PreparedArchive {
			public function get_url(): string {
				return 'https://example.test/archive.zip';
			}
			public function get_resolved_ref(): string {
				return 'a1b2c3d4e5f60718293a4b5c6d7e8f9012345678';
			}
			public function verify_current_head(): void {
			}
			public function cleanup(): void {
			}
		};
	}
}
