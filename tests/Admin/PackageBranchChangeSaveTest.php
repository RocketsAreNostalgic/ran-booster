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
use RAN\{Booster, Dashboard, ManagedRepository, Package, PackageOperation, PackageOperationService, PackageRepositoryRequestResolver, PackageSource, Plugin, Theme};
use RAN\Activity\ActivityStore;
use RAN\Admin\{PackageAdminController, PackagePagePresenter, ProviderSettingsPresenter};
use RAN\Deployment\{CredentialShapedRef, DeploymentAttemptRepository, DeploymentCheckFailure, DeploymentCoordinator, DeploymentOutcome, DeploymentPolicy, DeploymentRequest, DeploymentState, DeploymentStorageFailure, PackageSourceGate};
use RAN\PackageRemoval\{PackageRemovalGateway, PackageRemovalService};
use RAN\RepositoryProvider\Admin\ProviderAdminMetadata;
use RAN\RepositoryProvider\{ArchiveRequest, PreparedArchive, ProviderCode, ProviderMetadata, ProviderRegistry, RepositoryDescriptor, RepositoryLookupRequest, RepositoryProvider};
use RAN\Secrets\SecretsFile;
use RAN\Storage\{CredentialUsageReader, Database, PackageMutationResult, PackageStorageOperation, PluginNotFound, PluginRepository, RepositorySourceGuard, ThemeNotFound, ThemeRepository};
use RAN\Tests\Activity\ActivityConnection;
use RAN\Tests\Deployment\AttemptRepositoryDatabase;
use RAN\Tests\RepositoryProvider\Support\{ExternalFixturePreparedArchive, SuppliesProviderDiagnostics};
use RAN\Tests\Support\{CapturesBoosterLog, RepositorySourceGuardDatabase};
use RAN\Troubleshooting\{LocalTroubleshootingService, TroubleshootingService};
use RAN\WordPress\WordPressUpdaterLock;

final class PackageBranchChangeSaveTest extends TestCase {
	use CapturesBoosterLog;

	private const ADOPTION_TOKEN = 'gh:R_example:11111111-1111-4111-8111-111111111111';
	private const DEFAULT_COMMIT = 'a1b2c3d4e5f60718293a4b5c6d7e8f9012345678';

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

		$redirect = $dashboard->post_package_operation( 'edit-' . $type, $this->edit_input( $type, array( 'branch' => 'develop' ) ) );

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
			wp_verify_nonce( $query['_ran_booster_repository_branch_nonce'], PackageAdminController::repository_branch_check_action( $saved, $type ) )
		);

		$_GET = $query;
		self::assertSame(
			array(
				'operation'  => 'edit',
				'identifier' => $identifier,
			),
			( new PackageAdminController() )->add_success_notice( $dashboard, $type )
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
		$providers = new ProviderRegistry( array( new BranchChangeSaveProvider( default_branch: 'main' ) ) );

		// Stored on 'develop'; blank branch resolves to repository default 'main'.
		// First submit without signed confirmation refuses and records switch_confirm for 'main'.
		$plugin_diff      = $this->plugin( branch: 'develop' );
		$plugins_diff     = new BranchChangeSavePluginRepository( $plugin_diff );
		$coordinator_diff = new BranchChangeSaveCoordinator();
		$dashboard_diff   = $this->dashboard( $coordinator_diff, $plugin_diff, plugins: $plugins_diff );
		$controller_diff  = $this->controller( $plugins_diff, $coordinator_diff, $providers );

		self::assertFalse(
			$controller_diff->manage(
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
			)
		);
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
		self::assertSame( self::DEFAULT_COMMIT, $coordinator_diff->last_command?->selected_commit );
		self::assertSame( 'main', $plugin_diff->get_branch() );
		self::assertSame( 'edit-installed', $this->redirect_query( $redirect_diff )['ran_booster_result'] );

		// Stored on 'main'; blank branch resolves to repository default 'main' -> unchanged, no reinstall.
		$plugin_same      = $this->plugin( branch: 'main' );
		$plugins_same     = new BranchChangeSavePluginRepository( $plugin_same );
		$coordinator_same = new BranchChangeSaveCoordinator();
		$dashboard_same   = $this->dashboard( $coordinator_same, $plugin_same, plugins: $plugins_same );
		$redirect_same    = $this->controller( $plugins_same, $coordinator_same, $providers )->manage(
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
		$coordinator = new BranchChangeSaveCoordinator();
		$redirect    = $this->dashboard( $coordinator, $this->plugin() )->post_package_operation(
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
		$release_redirect    = $this->dashboard( $release_coordinator, $release_plugin, $this->theme( 'other', 'R_other' ) )->post_package_operation(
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

	/** @return array<string, array{0: DeploymentPolicy, 1: array<string, mixed>, 2: DeploymentPolicy}> */
	public static function disabled_branch_change_refusal_cases(): array {
		return array(
			'staying disabled' => array(
				DeploymentPolicy::DISABLED,
				array(
					'branch'                     => 'develop',
					'deployment_policy'          => DeploymentPolicy::DISABLED->value,
					'expected_deployment_policy' => DeploymentPolicy::DISABLED->value,
				),
				DeploymentPolicy::DISABLED,
			),
			'turning disabled' => array(
				DeploymentPolicy::MANUAL,
				array(
					'branch'            => 'develop',
					'deployment_policy' => DeploymentPolicy::DISABLED->value,
				),
				DeploymentPolicy::MANUAL,
			),
		);
	}

	/** @param array<string, mixed> $overrides */
	#[DataProvider( 'disabled_branch_change_refusal_cases' )]
	public function test_branch_change_while_updates_disabled_refuses_fail_closed(
		DeploymentPolicy $initial_policy,
		array $overrides,
		DeploymentPolicy $expected_policy
	): void {
		$plugin = $this->plugin();
		$plugin->set_deployment_policy( $initial_policy );
		$plugins     = new BranchChangeSavePluginRepository( $plugin );
		$coordinator = new BranchChangeSaveCoordinator();
		$dashboard   = $this->dashboard( $coordinator, $plugin, plugins: $plugins );

		self::assertFalse( $dashboard->post_package_operation( 'edit-plugin', $this->edit_input( 'plugin', $overrides ) ) );
		self::assertSame( 0, $coordinator->calls );
		self::assertSame( 0, $plugins->edit_calls );
		self::assertSame( 'main', $plugin->get_branch() );
		self::assertSame( $expected_policy, $plugin->get_deployment_policy() );
		self::assertSame( 'ran_booster_refused_policy_blocked', $dashboard->messages[0]['code'] );
	}

	public function test_branch_change_enabling_disabled_to_manual_installs_new_branch_and_commits_both(): void {
		$plugin = $this->plugin();
		$plugin->set_deployment_policy( DeploymentPolicy::DISABLED );
		$coordinator = new BranchChangeSaveCoordinator();
		$redirect    = $this->dashboard( $coordinator, $plugin )->post_package_operation(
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

		self::assertIsString( $redirect );
		self::assertSame( 1, $coordinator->calls );
		self::assertSame( 'develop', $plugin->get_branch() );
		self::assertSame( DeploymentPolicy::MANUAL, $plugin->get_deployment_policy() );
	}

	public function test_branch_change_while_branch_sources_paused_refuses_fail_closed_and_keeps_stored_branch(): void {
		$this->pause_branch_sources();

		$plugin      = $this->plugin();
		$plugins     = new BranchChangeSavePluginRepository( $plugin );
		$coordinator = new BranchChangeSaveCoordinator();
		$dashboard   = $this->dashboard( $coordinator, $plugin, plugins: $plugins );

		self::assertFalse( $dashboard->post_package_operation( 'edit-plugin', $this->edit_input( 'plugin', array( 'branch' => 'develop' ) ) ) );
		self::assertSame( 0, $coordinator->calls );
		self::assertSame( 0, $plugins->edit_calls );
		self::assertSame( 'main', $plugin->get_branch() );
		self::assertSame( 'warning', $dashboard->messages[0]['type'] );
		self::assertSame( 'ran_booster_refused_source_paused', $dashboard->messages[0]['code'] );
		self::assertStringContainsString( 'No files were changed.', $dashboard->messages[0]['message'] );
	}

	public function test_paused_reinstall_from_package_edit_and_list_renders_warning_notice_never_error(): void {
		$this->pause_branch_sources();
		$paused = new DeploymentCheckFailure( 'source_paused', 'Paused.' );

		// Package Edit: Save and reinstall keeps the info save notice and emits the paused refusal as a warning.
		$edit_coordinator = $this->throwing_coordinator( $paused );
		$edit_dashboard   = $this->dashboard( $edit_coordinator, $this->plugin() );
		self::assertFalse( $edit_dashboard->post_package_operation( 'edit-plugin', $this->edit_input( 'plugin', array( 'reinstall_after_save' => '1' ) ) ) );
		self::assertSame( 1, $edit_coordinator->calls );
		self::assertCount( 2, $edit_dashboard->messages );
		self::assertSame( 'info', $edit_dashboard->messages[0]['type'] );
		self::assertSame( 'Package settings were saved before the reinstall.', $edit_dashboard->messages[0]['message'] );
		self::assertSame( 'warning', $edit_dashboard->messages[1]['type'] );
		self::assertSame( 'ran_booster_refused_source_paused', $edit_dashboard->messages[1]['code'] );
		self::assertSame( 'package_update_failed', $edit_dashboard->messages[1]['feedback'] );

		$edit_html = $this->assert_warning_notices_without_error( $edit_dashboard->messages );
		self::assertStringContainsString( 'Package settings were saved before the reinstall.', $edit_html );
		self::assertStringContainsString( 'No files were changed.', $edit_html );

		// Package List: Row Reinstall emits the same warning refusal and never an error notice.
		$list_coordinator = $this->throwing_coordinator( $paused );
		$list_dashboard   = $this->dashboard( $list_coordinator, $this->plugin() );
		self::assertFalse( $list_dashboard->post_package_operation( 'update-plugin', $this->edit_input( 'plugin' ) ) );
		self::assertSame( 1, $list_coordinator->calls );
		self::assertCount( 1, $list_dashboard->messages );
		self::assertSame( 'warning', $list_dashboard->messages[0]['type'] );
		self::assertSame( 'ran_booster_refused_source_paused', $list_dashboard->messages[0]['code'] );
		$this->assert_warning_notices_without_error( $list_dashboard->messages );
	}

	public function test_saved_reinstall_refusal_clears_attempted_submission_while_failed_edit_keeps_it(): void {
		$this->pause_branch_sources();
		$GLOBALS['ran_booster_test_capabilities'] = array( 'manage_options' => true );
		$providers                                = new ProviderRegistry( array( new BranchChangeSaveProvider() ) );

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Test fixture saves and restores $_POST around controller calls.
		$previous_post = $_POST;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Test fixture saves and restores $_GET around controller calls.
		$previous_get = $_GET;
		try {
			$_GET = array( 'package' => 'example/example.php' );

			// Saved edit followed by a refused source_paused reinstall must NOT emit data-ran-booster-attempted.
			$saved_dashboard      = $this->dashboard( $this->throwing_coordinator( new DeploymentCheckFailure( 'source_paused', 'Paused.' ) ), $this->plugin(), providers: $providers );
			$reinstall_input      = $this->edit_input(
				'plugin',
				array(
					'action'               => 'edit-plugin',
					'reinstall_after_save' => '1',
				)
			);
			$_POST['ran_booster'] = $reinstall_input;

			self::assertFalse( $saved_dashboard->post_package_operation( 'edit-plugin', $reinstall_input ) );
			$saved_edit_html  = (string) $saved_dashboard->get_plugins();
			$saved_projection = $saved_dashboard->last_rendered_data['package_edit_projection'] ?? array();
			self::assertIsArray( $saved_projection );
			self::assertFalse( $saved_projection['provider_unavailable'] ?? null );
			self::assertSame( '', $saved_projection['submitted_action'] ?? null, 'A saved reinstall refusal clears form repopulation so the saved baseline is clean.' );
			self::assertFalse( $saved_projection['package_advanced_open'] ?? null );
			self::assertSame( 'main', $saved_projection['branch_value'] ?? null );
			self::assertSame( '', $saved_projection['subdirectory_value'] ?? null );
			self::assertSame( DeploymentPolicy::MANUAL->value, $saved_projection['deployment_policy'] ?? null );
			self::assertStringNotContainsString( 'data-ran-booster-attempted', $saved_edit_html );

			// Contrast: a failed edit save (refused before saving) still keeps the attempted submission values and data-ran-booster-attempted.
			$failed_dashboard     = $this->dashboard( new BranchChangeSaveCoordinator(), $this->plugin(), providers: $providers );
			$branch_change_input  = $this->edit_input(
				'plugin',
				array(
					'action'            => 'edit-plugin',
					'branch'            => 'develop',
					'subdirectory'      => 'packages/attempted',
					'deployment_policy' => DeploymentPolicy::AUTOMATIC->value,
				)
			);
			$_POST['ran_booster'] = $branch_change_input;

			self::assertFalse( $failed_dashboard->post_package_operation( 'edit-plugin', $branch_change_input ) );
			$failed_edit_html  = (string) $failed_dashboard->get_plugins();
			$failed_projection = $failed_dashboard->last_rendered_data['package_edit_projection'] ?? array();
			self::assertIsArray( $failed_projection );
			self::assertFalse( $failed_projection['provider_unavailable'] ?? null );
			self::assertSame( 'edit-plugin', $failed_projection['submitted_action'] ?? null );
			self::assertTrue( $failed_projection['package_advanced_open'] ?? null );
			self::assertSame( 'develop', $failed_projection['branch_value'] ?? null );
			self::assertSame( 'packages/attempted', $failed_projection['subdirectory_value'] ?? null );
			self::assertSame( DeploymentPolicy::AUTOMATIC->value, $failed_projection['deployment_policy'] ?? null );
			self::assertStringContainsString( 'data-ran-booster-attempted', $failed_edit_html );
			self::assertStringContainsString( 'value="develop"', $failed_edit_html );
			self::assertStringContainsString( 'value="packages/attempted"', $failed_edit_html );
		} finally {
			$_POST = $previous_post;
			$_GET  = $previous_get;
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
		$coordinator                             = $this->failed_coordinator( DeploymentOutcome::CODE_POLICY_BLOCKED, $correlation );
		$dashboard                               = $this->dashboard( $coordinator, $plugin, activity_store: new ActivityStore( $activity_db ) );

		self::assertFalse( $dashboard->post_package_operation( 'edit-plugin', $this->edit_input( 'plugin', array( 'branch' => 'develop' ) ) ) );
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
		$lock        = new BranchChangeSaveUpdaterLock();
		$coordinator = $this->failed_coordinator( $outcome_code, str_repeat( 'e', 32 ) );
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
		$plugin      = $this->plugin();
		$coordinator = $this->throwing_coordinator(
			DeploymentStorageFailure::contention(
				array(
					'id'             => 9,
					'correlation_id' => str_repeat( 'a', 32 ),
					'state'          => 'running',
					'package_type'   => 'plugin',
					'package_slug'   => 'example',
				)
			)
		);

		self::assertFalse( $this->dashboard( $coordinator, $plugin )->post_package_operation( 'edit-plugin', $this->edit_input( 'plugin', array( 'branch' => 'develop' ) ) ) );
		self::assertSame( 'main', $plugin->get_branch() );
		self::assertSame( 409, $GLOBALS['ran_booster_test_status_header'] );
	}

	public function test_concurrent_edit_during_failed_deploy_is_not_clobbered_by_rollback(): void {
		$plugin                  = $this->plugin();
		$coordinator             = $this->failed_coordinator( DeploymentOutcome::CODE_PROVIDER_FAILED, str_repeat( 'b', 32 ) );
		$coordinator->on_execute = static function () use ( $plugin ): void {
			// Another request concurrently updated the package to a newer source revision.
			$plugin->set_repository( new ManagedRepository( 'gh', 'owner/example', 'R_example', 'hotfix' ) );
			$plugin->set_source( PackageSource::BRANCH, 9 );
		};

		self::assertFalse( $this->dashboard( $coordinator, $plugin )->post_package_operation( 'edit-plugin', $this->edit_input( 'plugin', array( 'branch' => 'develop' ) ) ) );
		self::assertSame( 'hotfix', $plugin->get_branch(), 'Rollback must not overwrite a newer concurrent revision.' );
	}

	public function test_concurrent_policy_only_save_during_failed_deploy_is_not_clobbered_by_rollback(): void {
		$correlation = str_repeat( 'c', 32 );
		$plugin      = $this->plugin( branch: 'main' );
		$plugin->set_deployment_policy( DeploymentPolicy::AUTOMATIC );
		$plugins                 = new BranchChangeSavePluginRepository( $plugin );
		$coordinator             = $this->failed_coordinator( DeploymentOutcome::CODE_DEPLOYMENT_SNAPSHOT_CHANGED, $correlation );
		$coordinator->on_execute = static function () use ( $plugin ): void {
			// Concurrent policy-only save to Disabled leaves source_revision unchanged.
			$plugin->set_deployment_policy( DeploymentPolicy::DISABLED );
		};
		$dashboard               = $this->dashboard( $coordinator, $plugin, plugins: $plugins );

		[ $result, $lines ] = $this->post_edit_capturing_logs(
			$dashboard,
			array(
				'branch'                     => 'develop',
				'deployment_policy'          => DeploymentPolicy::AUTOMATIC->value,
				'expected_deployment_policy' => DeploymentPolicy::AUTOMATIC->value,
			)
		);

		self::assertFalse( $result );
		self::assertSame( 1, $plugins->edit_calls, 'Rollback must skip rather than write over a concurrent policy-only save.' );
		self::assertSame( DeploymentPolicy::DISABLED, $plugin->get_deployment_policy() );
		self::assertSame( 'develop', $plugin->get_branch() );
		$conflict_lines = self::matching_log_lines( $lines, 'branch_change_rollback_skipped_conflict' );
		self::assertCount( 1, $conflict_lines );
		self::assertStringContainsString( $correlation, $conflict_lines[0] );
	}

	public function test_provider_failure_during_resolve_leaves_stored_branch_unchanged(): void {
		$plugin      = $this->plugin();
		$plugins     = new BranchChangeSavePluginRepository( $plugin );
		$providers   = new ProviderRegistry( array( new BranchChangeSaveProvider( fail_archive: new \RuntimeException( 'Unauthorized', 401 ) ) ) );
		$coordinator = new BranchChangeSaveCoordinator();
		$dashboard   = $this->dashboard( $coordinator, $plugin, plugins: $plugins );

		self::assertFalse(
			$this->controller( $plugins, $coordinator, $providers )->manage(
				$dashboard,
				'edit-plugin',
				$this->edit_input( 'plugin', array( 'branch' => 'develop' ) ),
				true
			)
		);
		self::assertSame( 0, $coordinator->calls );
		self::assertSame( 'main', $plugin->get_branch() );
		self::assertSame( 'ran_booster_repository_error', $dashboard->messages[0]['code'] );
	}

	public function test_reinstall_after_save_with_changed_branch_deploys_once_and_restores_on_failure(): void {
		$reinstall_overrides = array(
			'branch'               => 'develop',
			'reinstall_after_save' => '1',
		);

		// Success case: deploys once (not twice) and redirects with 'update'.
		$plugin_ok      = $this->plugin();
		$coordinator_ok = new BranchChangeSaveCoordinator();
		$redirect       = $this->dashboard( $coordinator_ok, $plugin_ok )->post_package_operation( 'edit-plugin', $this->edit_input( 'plugin', $reinstall_overrides ) );
		self::assertIsString( $redirect );
		self::assertSame( 1, $coordinator_ok->calls );
		self::assertSame( 'develop', $plugin_ok->get_branch() );
		$reinstall_query = $this->redirect_query( $redirect );
		self::assertSame( 'update', $reinstall_query['ran_booster_result'] );
		self::assertArrayNotHasKey( 'ran_booster_repository_branch_check', $reinstall_query );

		// Failure case: restores branch and does not emit the misleading "settings were saved" info notice.
		$plugin_fail      = $this->plugin();
		$coordinator_fail = $this->failed_coordinator( DeploymentOutcome::CODE_PROVIDER_FAILED, str_repeat( 'd', 32 ) );
		$dashboard_fail   = $this->dashboard( $coordinator_fail, $plugin_fail );
		self::assertFalse( $dashboard_fail->post_package_operation( 'edit-plugin', $this->edit_input( 'plugin', $reinstall_overrides ) ) );
		self::assertSame( 1, $coordinator_fail->calls );
		self::assertSame( 'main', $plugin_fail->get_branch() );
		self::assertCount( 1, $dashboard_fail->messages );
		self::assertSame( 'error', $dashboard_fail->messages[0]['type'] );
	}

	public function test_stale_branch_change_form_returns_conflict_without_deploying(): void {
		$plugin      = $this->plugin( branch: 'main' );
		$coordinator = new BranchChangeSaveCoordinator();
		$dashboard   = $this->dashboard( $coordinator, $plugin );

		self::assertFalse(
			$dashboard->post_package_operation(
				'edit-plugin',
				$this->edit_input(
					'plugin',
					array(
						'branch'          => 'develop',
						'expected_branch' => 'other-branch',
					)
				)
			)
		);
		self::assertSame( 0, $coordinator->calls );
		self::assertSame( 'main', $plugin->get_branch() );
		self::assertSame( 409, $GLOBALS['ran_booster_test_status_header'] );
		self::assertSame( 'ran_booster_package_edit_conflict', $dashboard->messages[0]['code'] );
	}

	public function test_presenter_reads_deployed_commit_from_last_successful_attempt_only(): void {
		$plugin      = $this->plugin( branch: 'main' );
		$db          = new AttemptRepositoryDatabase();
		$request     = new DeploymentRequest( 'owner/example', null, false, 'main', 'example', null, DeploymentPolicy::MANUAL, 1, installed_identifier: 'example/example.php', adoption_token: self::ADOPTION_TOKEN );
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
			'resolved_ref'            => self::DEFAULT_COMMIT,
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
		$presenter   = PackagePagePresenter::plugin();

		self::assertSame( 'a1b2c3d', $presenter->edit( $plugin, array(), null, 'branch', false, $attempts )['package_source']['deployed_commit'] );
		self::assertNull( $presenter->edit( $this->plugin( branch: 'develop' ), array(), null, 'branch', false, $attempts )['package_source']['deployed_commit'] );

		$empty_attempts = new DeploymentAttemptRepository( new AttemptRepositoryDatabase(), 'wp_ran_booster_deployment_attempts', database_lifecycle: $this->createStub( Database::class ) );
		self::assertNull( $presenter->edit( $plugin, array(), null, 'branch', false, $empty_attempts )['package_source']['deployed_commit'] );

		$release_plugin = $this->plugin( branch: 'main' );
		$release_plugin->set_source( PackageSource::RELEASE_ASSET, 2 );
		self::assertNull( $presenter->edit( $release_plugin, array(), null, 'release_asset', false, $attempts )['package_source']['deployed_commit'] );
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
		$plugin      = $this->plugin( branch: 'main' );
		$plugins     = new BranchChangeSavePluginRepository( $plugin );
		$coordinator = $this->failed_coordinator( $outcome_code, str_repeat( '7', 32 ) );
		$dashboard   = $this->dashboard( $coordinator, $plugin, plugins: $plugins );

		self::assertFalse( $dashboard->post_package_operation( 'edit-plugin', $this->edit_input( 'plugin', array( 'branch' => 'develop' ) ) ) );
		self::assertSame( 1, $coordinator->calls );
		self::assertSame( 1, $plugins->edit_calls, 'NEEDS_ATTENTION outcomes must not invoke rollback.' );
		self::assertSame( 'develop', $plugin->get_branch(), 'Stored branch must stay on the attempted branch for operator reconciliation.' );
		self::assertStringContainsString( str_repeat( '7', 32 ), $dashboard->messages[0]['message'] );
		self::assertStringNotContainsString( 'could not restore the previous stored branch', $dashboard->messages[0]['message'] );
	}

	/** @return array<string, array{0: \Throwable, 1: bool, 2: ?string}> */
	public static function uncertain_deploy_throw_cases(): array {
		return array(
			'left_running storage failure'        => array(
				DeploymentStorageFailure::left_running(
					array(
						'id'             => 14,
						'correlation_id' => str_repeat( '8', 32 ),
						'state'          => 'running',
						'package_type'   => 'plugin',
						'package_slug'   => 'example',
					)
				),
				false,
				str_repeat( '8', 32 ),
			),
			'activity listener runtime exception' => array( new \RuntimeException( 'Activity listener failed after install.' ), false, null ),
			'storage inconsistent after deploy'   => array( DeploymentStorageFailure::inconsistent(), false, null ),
			'post-admission check failure'        => array(
				new DeploymentCheckFailure( DeploymentOutcome::CODE_DEPLOYMENT_SNAPSHOT_CHANGED, 'The managed package changed after this form was opened.' ),
				true,
				null,
			),
			'post-admission credential ref'       => array( new CredentialShapedRef(), true, null ),
			'post-admission storage contention'   => array(
				DeploymentStorageFailure::contention(
					array(
						'id'             => 19,
						'correlation_id' => str_repeat( '5', 32 ),
						'state'          => 'running',
						'package_type'   => 'plugin',
						'package_slug'   => 'example',
					)
				),
				true,
				null,
			),
		);
	}

	#[DataProvider( 'uncertain_deploy_throw_cases' )]
	public function test_uncertain_or_post_admission_deploy_throw_never_rolls_back_and_logs_skipped_event(
		\Throwable $thrown,
		bool $admitted,
		?string $expected_correlation
	): void {
		$plugin    = $this->plugin( branch: 'main' );
		$plugins   = new BranchChangeSavePluginRepository( $plugin );
		$dashboard = $this->dashboard( $this->throwing_coordinator( $thrown, $admitted ), $plugin, plugins: $plugins );

		[ $result, $lines ] = $this->post_edit_capturing_logs( $dashboard, array( 'branch' => 'develop' ) );

		self::assertFalse( $result );
		self::assertSame( 1, $plugins->edit_calls, 'Uncertain or post-admission throw from execute_manual must not roll back.' );
		self::assertSame( 'develop', $plugin->get_branch(), 'Stored branch must stay on attempted branch.' );
		$skipped = self::matching_log_lines( $lines, 'branch_change_rollback_skipped_uncertain' );
		self::assertCount( 1, $skipped, 'Must log branch_change_rollback_skipped_uncertain.' );
		if ( null !== $expected_correlation ) {
			self::assertStringContainsString( $expected_correlation, $skipped[0] );
		}
	}

	public function test_allowlisted_pre_mutation_check_failure_from_deploy_still_rolls_back(): void {
		$plugin    = $this->plugin( branch: 'main' );
		$plugins   = new BranchChangeSavePluginRepository( $plugin );
		$dashboard = $this->dashboard(
			$this->throwing_coordinator(
				new DeploymentCheckFailure( DeploymentOutcome::CODE_DEPLOYMENT_SNAPSHOT_CHANGED, 'The managed package changed after this form was opened.' )
			),
			$plugin,
			plugins: $plugins
		);

		[ $result, $lines ] = $this->post_edit_capturing_logs( $dashboard, array( 'branch' => 'develop' ) );

		self::assertFalse( $result );
		self::assertSame( 2, $plugins->edit_calls, 'Pre-mutation DeploymentCheckFailure must roll back.' );
		self::assertSame( 'main', $plugin->get_branch() );
		self::assertSame( 'ran_booster_refused_deployment_snapshot_changed', $dashboard->messages[0]['code'] );
		self::assertNotSame( array(), self::matching_log_lines( $lines, 'branch_change_rollback_restored' ), 'Successful rollback after DeploymentCheckFailure must be logged.' );
	}

	/** @return array<string, array{bool}> */
	public static function lock_release_failure_modes(): array {
		return array(
			'returns false' => array( false ),
			'throws'        => array( true ),
		);
	}

	#[DataProvider( 'lock_release_failure_modes' )]
	public function test_lock_release_failure_after_committed_edit_restores_stored_branch( bool $throw_on_release ): void {
		$plugin      = $this->plugin( branch: 'main' );
		$plugins     = new BranchChangeSavePluginRepository( $plugin );
		$lock        = new BranchChangeSaveUpdaterLock();
		$coordinator = new BranchChangeSaveCoordinator();
		if ( $throw_on_release ) {
			$lock->release_exception = new \RuntimeException( 'lock store unavailable' );
		} else {
			$lock->fail_release = true;
		}

		[ $result, $lines ] = $this->post_edit_capturing_logs(
			$this->dashboard( $coordinator, $plugin, plugins: $plugins, lock: $lock ),
			array( 'branch' => 'develop' )
		);

		self::assertFalse( $result );
		self::assertSame( 0, $coordinator->calls, 'Deploy must not run when lock release fails.' );
		self::assertSame( 2, $plugins->edit_calls, 'Committed edit must be rolled back after lock release failure.' );
		self::assertSame( 'main', $plugin->get_branch() );
		self::assertNotSame( array(), self::matching_log_lines( $lines, 'branch_change_rollback_restored' ), 'Successful rollback after lock-release failure must be logged.' );
	}

	/** @return array<string, array{0: string, 1: PackageMutationResult, 2: string, 3: string, 4: bool}> */
	public static function rollback_write_outcome_cases(): array {
		return array(
			'storage write failure' => array(
				str_repeat( 'f', 32 ),
				PackageMutationResult::failed( PackageStorageOperation::UPDATE, 'ran_booster_storage_write_failed', 'Storage unavailable.' ),
				DeploymentOutcome::CODE_ARCHIVE_DOWNLOAD_FAILED,
				'branch_change_rollback_failed',
				true,
			),
			'cas conflict'          => array(
				str_repeat( '9', 32 ),
				PackageMutationResult::conflict( PackageStorageOperation::UPDATE, 'ran_booster_storage_revision_conflict', 'Concurrent edit.' ),
				DeploymentOutcome::CODE_PROVIDER_FAILED,
				'branch_change_rollback_skipped_conflict',
				false,
			),
		);
	}

	#[DataProvider( 'rollback_write_outcome_cases' )]
	public function test_rollback_storage_failure_and_cas_conflict_preserve_correlation_and_log_event(
		string $correlation,
		PackageMutationResult $rollback_result,
		string $outcome_code,
		string $expected_log_event,
		bool $expect_restore_warning
	): void {
		$plugin           = $this->plugin( branch: 'main' );
		$plugins          = new BranchChangeSavePluginRepository( $plugin );
		$plugins->on_edit = static fn ( int $call ): ?PackageMutationResult => 2 === $call ? $rollback_result : null;
		$dashboard        = $this->dashboard( $this->failed_coordinator( $outcome_code, $correlation ), $plugin, plugins: $plugins );

		[ $result, $lines ] = $this->post_edit_capturing_logs( $dashboard, array( 'branch' => 'develop' ) );

		self::assertFalse( $result );
		self::assertSame( 'develop', $plugin->get_branch() );
		self::assertSame( 'package_update_failed', $dashboard->messages[0]['feedback'] );
		self::assertStringContainsString( $correlation, $dashboard->messages[0]['message'] );
		if ( $expect_restore_warning ) {
			self::assertStringContainsString( 'Booster could not restore the previous stored branch automatically.', $dashboard->messages[0]['message'] );
		} else {
			self::assertStringNotContainsString( 'could not restore the previous stored branch', $dashboard->messages[0]['message'] );
		}
		$matched = self::matching_log_lines( $lines, $expected_log_event );
		self::assertCount( 1, $matched );
		self::assertStringContainsString( $correlation, $matched[0] );
	}

	/** @return array<string, array{0: string, 1: array<string, mixed>, 2: int, 3: bool}> */
	public static function disabled_controller_refusal_cases(): array {
		return array(
			'explicit changed branch skips provider'     => array(
				'main',
				array(
					'branch'            => 'develop',
					'deployment_policy' => DeploymentPolicy::DISABLED->value,
				),
				0,
				true,
			),
			'blank branch resolves default then refuses' => array(
				'develop',
				array(
					'branch'            => '',
					'expected_branch'   => 'develop',
					'deployment_policy' => DeploymentPolicy::DISABLED->value,
				),
				1,
				false,
			),
		);
	}

	/** @param array<string, mixed> $overrides */
	#[DataProvider( 'disabled_controller_refusal_cases' )]
	public function test_disabled_branch_change_refuses_before_provider_and_blank_branch_checks_default(
		string $stored_branch,
		array $overrides,
		int $expected_lookups,
		bool $check_status_and_copy
	): void {
		$provider    = new BranchChangeSaveProvider( default_branch: 'main' );
		$plugin      = $this->plugin( branch: $stored_branch );
		$plugins     = new BranchChangeSavePluginRepository( $plugin );
		$coordinator = new BranchChangeSaveCoordinator();
		$dashboard   = $this->dashboard( $coordinator, $plugin, plugins: $plugins );

		self::assertFalse(
			$this->controller( $plugins, $coordinator, new ProviderRegistry( array( $provider ) ) )->manage(
				$dashboard,
				'edit-plugin',
				$this->edit_input( 'plugin', $overrides ),
				true
			)
		);
		self::assertSame( $expected_lookups, $provider->lookups );
		self::assertSame( 0, $plugins->edit_calls );
		self::assertSame( 0, $coordinator->calls );
		self::assertSame( $stored_branch, $plugin->get_branch() );
		self::assertSame( 'ran_booster_branch_change_updates_disabled', $dashboard->messages[0]['code'] );
		if ( $check_status_and_copy ) {
			self::assertSame( 400, $GLOBALS['ran_booster_test_status_header'] );
			self::assertStringContainsString( 'Updates are set to Disabled', $dashboard->messages[0]['message'] );
		}
	}

	/** @return array<string, array{0: 'disabled'|'paused'|'working_copy', 1: string, 2: ?string}> */
	public static function blocked_preview_cases(): array {
		return array(
			'disabled'     => array( 'disabled', 'Updates are set to Disabled', null ),
			'paused'       => array( 'paused', 'Branch updates are paused by a site setting', 'data-ran-booster-branch-paused="1"' ),
			'working_copy' => array( 'working_copy', 'version-controlled working copy', 'data-ran-booster-branch-working-copy="1"' ),
		);
	}

	/** @param 'disabled'|'paused'|'working_copy' $reason */
	#[DataProvider( 'blocked_preview_cases' )]
	public function test_preview_summary_and_edit_view_render_accurate_copy_when_blocked(
		string $reason,
		string $expected_copy,
		?string $expected_attr
	): void {
		self::assertStringContainsString(
			$expected_copy,
			PackagePagePresenter::branch_change_preview_summary( 'develop', 'main', 'a1b2c3d', $reason )
		);

		$_POST   = array( 'ran_booster' => array( 'branch' => 'develop' ) );
		$package = $this->plugin( branch: 'main' );
		if ( 'disabled' === $reason ) {
			$package->set_deployment_policy( DeploymentPolicy::DISABLED );
		}
		$html = $this->render_edit_view(
			PackagePagePresenter::plugin(),
			$package,
			'a1b2c3d',
			working_copy: 'working_copy' === $reason,
			paused: 'paused' === $reason
		);

		self::assertStringContainsString( $expected_copy, $html );
		self::assertStringNotContainsString( 'Saving installs the develop branch now', $html );
		self::assertStringContainsString( 'data-ran-booster-branch-change-warning hidden>', $html );
		if ( null !== $expected_attr ) {
			self::assertStringContainsString( $expected_attr, $html );
		}
	}

	public function test_preview_summary_copy_and_edit_view_rendering(): void {
		foreach ( array(
			array( 'develop', 'a1b2c3d', 'Saving installs the develop branch now, replacing main @ a1b2c3d.' ),
			array( 'develop', null, 'Saving installs the develop branch now, replacing main.' ),
			array( '', 'a1b2c3d', "Saving installs the repository's default branch now, replacing main @ a1b2c3d." ),
			array( '', null, "Saving installs the repository's default branch now, replacing main." ),
		) as [ $target_branch, $commit, $expected ] ) {
			self::assertSame( $expected, PackagePagePresenter::branch_change_preview_summary( $target_branch, 'main', $commit ) );
		}

		foreach ( array( PackagePagePresenter::plugin(), PackagePagePresenter::theme() ) as $presenter ) {
			$package = $this->package_for_presenter( $presenter, 'main' );

			// Initial GET (unchanged branch): preview is present but hidden, carrying saved branch + deployed commit.
			$_POST       = array();
			$html_hidden = $this->render_edit_view( $presenter, $package, 'a1b2c3d' );
			self::assertStringContainsString( 'id="ran-booster-branch-change-preview"', $html_hidden );
			self::assertStringContainsString( 'data-ran-booster-saved-branch="main"', $html_hidden );
			self::assertStringContainsString( 'data-ran-booster-deployed-commit="a1b2c3d"', $html_hidden );
			self::assert_preview_visible( $html_hidden, false );
			self::assertStringContainsString( 'Booster can&#039;t tell whether this is newer than what&#039;s installed until it downloads the branch.', $html_hidden );
			self::assertStringContainsString( 'Installs immediately. Changing the branch or subdirectory replaces the code, but it cannot roll back database changes. If this matters, have a recent database backup ready.', $html_hidden );
			self::assertStringContainsString( 'data-ran-booster-saved-subdirectory=""', $html_hidden );
			self::assertStringContainsString( 'data-ran-booster-subdirectory-change-warning hidden>Changing the branch or subdirectory replaces the code, but it cannot roll back database changes. If this matters, have a recent database backup ready.', $html_hidden );

			// Failed POST repopulating a changed branch: visible immediately with exact preview sentence.
			$_POST        = array( 'ran_booster' => array( 'branch' => 'develop' ) );
			$html_visible = $this->render_edit_view( $presenter, $package, 'a1b2c3d' );
			self::assert_preview_visible( $html_visible, true );
			self::assertStringContainsString( 'Saving installs the develop branch now, replacing main @ a1b2c3d.', $html_visible );
			self::assertStringContainsString( 'data-ran-booster-subdirectory-change-warning hidden>', $html_visible );

			// Without recorded commit: clean fallback without "@".
			$html_no_commit = $this->render_edit_view( $presenter, $package, null );
			self::assertStringContainsString( 'Saving installs the develop branch now, replacing main.', $html_no_commit );
			self::assertStringNotContainsString( 'replacing main @', $html_no_commit );

			// Releases package: preview does not render.
			$release_pkg = $this->package_for_presenter( $presenter, 'main' );
			$release_pkg->set_source( PackageSource::RELEASE_ASSET, 2 );
			self::assertStringNotContainsString( 'id="ran-booster-branch-change-preview"', $this->render_edit_view( $presenter, $release_pkg, 'a1b2c3d' ) );
		}
	}

	public function test_subdirectory_only_edit_saves_without_deploying(): void {
		$plugin      = $this->plugin( branch: 'main', subdirectory: 'packages/old' );
		$plugins     = new BranchChangeSavePluginRepository( $plugin );
		$coordinator = new BranchChangeSaveCoordinator();

		$result = $this->dashboard( $coordinator, $plugin, plugins: $plugins )->post_package_operation(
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
		foreach ( array(
			''                 => '',
			'   '              => '',
			'packages/app'     => 'packages/app',
			'  packages/app/ ' => 'packages/app',
			'/'                => '/',
			'/packages/app'    => '/packages/app',
			'/packages/app/'   => '/packages/app/',
			'packages/app//'   => 'packages/app/',
		) as $raw => $expected ) {
			self::assertSame( $expected, PackagePagePresenter::normalize_preview_subdirectory( $raw ) );
		}
		self::assertSame(
			'Saving updates the subdirectory to packages/app. It takes effect on the next deploy.',
			PackagePagePresenter::subdirectory_change_preview_summary( '  packages/app/  ' )
		);
		self::assertSame(
			'Saving updates the subdirectory to the repository root. It takes effect on the next deploy.',
			PackagePagePresenter::subdirectory_change_preview_summary( '   ' )
		);

		$next_deploy_new = 'Saving updates the subdirectory to packages/new. It takes effect on the next deploy.';

		foreach ( array( PackagePagePresenter::plugin(), PackagePagePresenter::theme() ) as $presenter ) {
			$package = $this->package_for_presenter( $presenter, 'main', 'packages/old' );

			// Unchanged GET and normalized-equivalent POST keep the preview hidden.
			$html_hidden = $this->render_edit_for_post( $presenter, $package );
			self::assertStringContainsString( 'class="regular-text ran-booster-subdirectory-input"', $html_hidden );
			self::assertStringContainsString( 'data-ran-booster-saved-subdirectory="packages/old"', $html_hidden );
			self::assert_preview_visible( $html_hidden, false );
			self::assert_preview_visible( $this->render_edit_for_post( $presenter, $package, 'main', '  packages/old/  ' ), false );

			// Subdirectory-only change (named -> named): visible, honest next-deploy copy, immediate warnings hidden.
			$html_subdir = $this->render_edit_for_post( $presenter, $package, 'main', 'packages/new/' );
			self::assert_preview_visible( $html_subdir, true );
			self::assertStringContainsString( $next_deploy_new, $html_subdir );
			self::assertStringNotContainsString( 'Saving installs', $html_subdir );
			self::assertStringContainsString( 'data-ran-booster-branch-change-warning hidden>', $html_subdir );
			self::assertStringContainsString( 'data-ran-booster-subdirectory-change-warning>Changing the branch or subdirectory replaces the code, but it cannot roll back database changes. If this matters, have a recent database backup ready.', $html_subdir );

			// Subdirectory-only change (named -> repository root).
			$html_to_root = $this->render_edit_for_post( $presenter, $package, 'main', '   ' );
			self::assert_preview_visible( $html_to_root, true );
			self::assertStringContainsString( 'Saving updates the subdirectory to the repository root. It takes effect on the next deploy.', $html_to_root );
			self::assertStringContainsString( 'data-ran-booster-subdirectory-change-warning>', $html_to_root );

			// Both branch and subdirectory changed: installs immediately, hides subdirectory-only warning.
			$html_both = $this->render_edit_for_post( $presenter, $package, 'develop', 'packages/new' );
			self::assert_preview_visible( $html_both, true );
			self::assertStringContainsString( 'Saving installs the develop branch now, replacing main @ a1b2c3d.', $html_both );
			self::assertStringContainsString( 'data-ran-booster-branch-change-warning>Installs immediately. Changing the branch or subdirectory replaces the code, but it cannot roll back database changes. If this matters, have a recent database backup ready.', $html_both );
			self::assertStringContainsString( 'data-ran-booster-subdirectory-change-warning hidden>', $html_both );

			// Both changed while blocked (Disabled): blocked summary shown, all warnings hidden.
			$disabled_pkg = $this->package_for_presenter( $presenter, 'main', 'packages/old' );
			$disabled_pkg->set_deployment_policy( DeploymentPolicy::DISABLED );
			$html_both_blocked = $this->render_edit_for_post( $presenter, $disabled_pkg, 'develop', 'packages/new' );
			self::assertStringContainsString( 'Updates are set to Disabled', $html_both_blocked );
			self::assertStringContainsString( 'data-ran-booster-branch-change-warning hidden>', $html_both_blocked );
			self::assertStringContainsString( 'data-ran-booster-subdirectory-change-warning hidden>', $html_both_blocked );

			// Subdirectory-only change while Disabled, paused, or working copy still shows honest next-deploy preview.
			$html_subdir_disabled = $this->render_edit_for_post( $presenter, $disabled_pkg, 'main', 'packages/new' );
			self::assertStringContainsString( $next_deploy_new, $html_subdir_disabled );
			self::assertStringContainsString( 'data-ran-booster-subdirectory-change-warning>', $html_subdir_disabled );
			self::assertStringContainsString( $next_deploy_new, $this->render_edit_for_post( $presenter, $package, 'main', 'packages/new', paused: true ) );
			self::assertStringContainsString( $next_deploy_new, $this->render_edit_for_post( $presenter, $package, 'main', 'packages/new', working_copy: true ) );

			// Invalid leading slash never matches root; HTML-like values are escaped.
			$root_pkg = $this->package_for_presenter( $presenter, 'main', null );
			self::assertStringContainsString(
				'Saving updates the subdirectory to /. It takes effect on the next deploy.',
				$this->render_edit_for_post( $presenter, $root_pkg, 'main', '/' )
			);
			$html_escaped = $this->render_edit_for_post( $presenter, $root_pkg, 'main', 'a & b' );
			self::assertStringContainsString( 'Saving updates the subdirectory to a &amp; b. It takes effect on the next deploy.', $html_escaped );
			self::assertStringNotContainsString( 'Saving updates the subdirectory to a & b.', $html_escaped );

			// Provider unavailable ($branch_read_only) suppresses the preview even on changed POST.
			self::assertStringNotContainsString(
				'id="ran-booster-branch-change-preview"',
				$this->render_edit_for_post( $presenter, $package, 'develop', 'packages/new', provider_available: false )
			);
		}
	}

	private function pause_branch_sources(): void {
		$GLOBALS['ran_booster_test_environment_type']  = 'production';
		$GLOBALS['ran_booster_general_preference_raw'] = \RAN\Settings\maybe_serialize( array() );
		$this->reset_source_gate();
	}

	private function failed_coordinator( string $outcome_code, string $correlation_id ): BranchChangeSaveCoordinator {
		$coordinator         = new BranchChangeSaveCoordinator();
		$coordinator->result = array(
			'status'         => 'failed',
			'correlation_id' => $correlation_id,
			'outcome_code'   => $outcome_code,
		);
		return $coordinator;
	}

	private function throwing_coordinator( \Throwable $failure, bool $admitted = false ): BranchChangeSaveCoordinator {
		$coordinator           = new BranchChangeSaveCoordinator();
		$coordinator->admitted = $admitted;
		$coordinator->failure  = $failure;
		return $coordinator;
	}

	/**
	 * @param array<string, mixed> $overrides
	 * @return array{0: bool|string, 1: list<string>}
	 */
	private function post_edit_capturing_logs( Dashboard $dashboard, array $overrides = array() ): array {
		$this->start_log_capture();
		try {
			$result = $dashboard->post_package_operation( 'edit-plugin', $this->edit_input( 'plugin', $overrides ) );
			$lines  = $this->captured_log_lines();
		} finally {
			$this->stop_log_capture();
		}

		return array( $result, $lines );
	}

	/**
	 * @param list<string> $lines
	 * @return list<string>
	 */
	private static function matching_log_lines( array $lines, string $event ): array {
		return array_values( array_filter( $lines, static fn ( string $line ): bool => str_contains( $line, $event ) ) );
	}

	/** @param list<mixed> $notice_messages */
	private function assert_warning_notices_without_error( array $notice_messages ): string {
		$messages = $notice_messages;
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/notices.php';
		$html = (string) ob_get_clean();

		self::assertStringContainsString( 'notice-warning', $html );
		self::assertStringContainsString( 'is-warning', $html );
		self::assertStringContainsString( 'data-ran-booster-ui-notice-intent="warning"', $html );
		self::assertStringNotContainsString( 'notice-error', $html );
		self::assertStringNotContainsString( 'is-error', $html );
		self::assertStringNotContainsString( 'data-ran-booster-ui-notice-intent="error"', $html );

		return $html;
	}

	private static function assert_preview_visible( string $html, bool $visible ): void {
		if ( $visible ) {
			self::assertMatchesRegularExpression( '/<div id="ran-booster-branch-change-preview"[^>]*data-ran-booster-ui-notice-intent="info"[^>]*>/', $html );
			self::assertDoesNotMatchRegularExpression( '/<div id="ran-booster-branch-change-preview"[^>]*\bhidden\b[^>]*>/', $html );
			return;
		}
		self::assertMatchesRegularExpression( '/<div id="ran-booster-branch-change-preview"[^>]*\bhidden\b[^>]*data-ran-booster-ui-notice-intent="info"[^>]*>/', $html );
	}

	private function package_for_presenter( PackagePagePresenter $presenter, string $branch = 'main', ?string $subdirectory = null ): Package {
		return 'plugin' === $presenter->get_type()
			? $this->plugin( branch: $branch, subdirectory: $subdirectory )
			: $this->theme( branch: $branch, subdirectory: $subdirectory );
	}

	private function render_edit_for_post(
		PackagePagePresenter $presenter,
		Package $package,
		?string $branch = null,
		?string $subdirectory = null,
		bool $working_copy = false,
		bool $paused = false,
		bool $provider_available = true
	): string {
		$_POST = null === $branch && null === $subdirectory
			? array()
			: array(
				'ran_booster' => array(
					'branch'       => (string) $branch,
					'subdirectory' => (string) $subdirectory,
				),
			);
		return $this->render_edit_view( $presenter, $package, 'a1b2c3d', $working_copy, $paused, $provider_available );
	}

	private function controller(
		BranchChangeSavePluginRepository $plugins,
		BranchChangeSaveCoordinator $coordinator,
		ProviderRegistry $providers
	): PackageAdminController {
		$themes = new BranchChangeSaveThemeRepository( $this->theme() );
		return new PackageAdminController(
			operations: $this->service( $plugins, $themes, $coordinator ),
			repositories: new PackageRepositoryRequestResolver( $providers ),
			plugins: $plugins,
			themes: $themes,
			providers: $providers
		);
	}

	/**
	 * @param 'plugin'|'theme'     $type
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
				'Name'    => 'Example Plugin',
				'Version' => '1.0.0',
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
		?WordPressUpdaterLock $lock = null,
		?ActivityStore $activity_store = null,
		?ProviderRegistry $providers = null
	): BranchChangeSaveDashboard {
		$plugins ??= new BranchChangeSavePluginRepository( $plugin ?? $this->plugin() );
		$themes    = new BranchChangeSaveThemeRepository( $theme ?? $this->theme() );
		$service   = $this->service( $plugins, $themes, $coordinator, $lock );
		$secrets   = new SecretsFile( null, array() );
		$registry  = $providers ?? new ProviderRegistry( array() );

		return new BranchChangeSaveDashboard(
			new Database(),
			$plugins,
			new Booster(),
			$themes,
			new ProviderSettingsPresenter( $registry, $secrets, new CredentialUsageReader() ),
			new TroubleshootingService( new LocalTroubleshootingService( $secrets ), $registry ),
			package_operations: $service,
			providers: $providers,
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
		bool $provider_available = true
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
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Test helper passes the submitted payload as Dashboard::render_package_page() does.
		$submitted_package = isset( $_POST['ran_booster'] ) && is_array( $_POST['ran_booster'] ) ? $_POST['ran_booster'] : null;
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/edit.php';
		return (string) ob_get_clean();
	}

	/** Reset PackageSourceGate's private static unreadable-log cache (no public reset seam exists). */
	private function reset_source_gate(): void {
		( new \ReflectionProperty( PackageSourceGate::class, 'logged_unreadable' ) )->setValue( null, array() );
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Test collaborator stays beside the tests that exercise it.
final class BranchChangeSaveDashboard extends Dashboard {
	/** @var array<string, mixed> */
	public array $last_rendered_data = array();

	/** @param array<string, mixed> $data */
	protected function render( string $view, array $data = array() ): mixed {
		$this->last_rendered_data = $data;
		if ( 'packages/edit' !== $view ) {
			return '';
		}
		$package_provider_settings = $data['package_provider_settings'] ?? array();
		$package_branch_readiness  = $data['package_branch_readiness'] ?? null;
		$package                   = $data['package'] ?? null;
		$package_view              = $data['package_view'] ?? null;
		$package_extension_panels  = $data['package_extension_panels'] ?? array();
		$package_source            = $data['package_source'] ?? array();
		$package_paused            = $data['package_paused'] ?? false;
		$package_working_copy      = $data['package_working_copy'] ?? false;
		$package_confirm_action    = $data['package_confirm_action'] ?? null;
		$package_edit_projection   = $data['package_edit_projection'] ?? null;
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/edit.php';
		return (string) ob_get_clean();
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
	use SuppliesProviderDiagnostics;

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
			admin: new ProviderAdminMetadata( array(), array() ),
			archive_api_version: 2
		);
	}

	public function resolve_repository( RepositoryLookupRequest $request ): RepositoryDescriptor {
		++$this->lookups;
		return new RepositoryDescriptor( ProviderCode::parse( 'gh' ), $request->locator, 'example', 'R_example', false, $this->default_branch, $request->credential_id );
	}

	public function prepare_archive( ArchiveRequest $request ): PreparedArchive {
		unset( $request );
		if ( null !== $this->fail_archive ) {
			throw $this->fail_archive;
		}
		return new ExternalFixturePreparedArchive( 'https://example.test/archive.zip', 'a1b2c3d4e5f60718293a4b5c6d7e8f9012345678' );
	}
}
