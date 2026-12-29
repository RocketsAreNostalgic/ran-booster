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

use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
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
use RAN\Tests\RepositoryProvider\Support\ExternalFixturePreparedArchive;
use RAN\Tests\Support\{AssertsMarkupStrings, CapturesBoosterLog, RepositorySourceGuardDatabase, StubRepositoryProvider};
use RAN\Troubleshooting\{LocalTroubleshootingService, TroubleshootingService};
use RAN\WordPress\WordPressUpdaterLock;

final class PackageBranchChangeSaveTest extends TestCase {
	use AssertsMarkupStrings;
	use CapturesBoosterLog;

	private const string ADOPTION_TOKEN = 'gh:R_example:11111111-1111-4111-8111-111111111111';
	private const string DEFAULT_COMMIT = 'a1b2c3d4e5f60718293a4b5c6d7e8f9012345678';

	#[Before]
	protected function set_up(): void {
		$this->reset_globals();
		$GLOBALS['ran_booster_test_status_header']            = null;
		$GLOBALS['ran_booster_test_capabilities']             = array();
		$GLOBALS['ran_booster_admin_view_filters']            = array();
		$GLOBALS['ran_booster_admin_test_translations']       = array();
		$GLOBALS['ran_booster_package_view_translations']     = array();
		$GLOBALS['ran_booster_repository_admin_translations'] = array();
	}

	#[After]
	protected function tear_down(): void {
		$this->stop_log_capture();
		$this->reset_globals();
		unset( $GLOBALS['ran_booster_test_status_header'], $GLOBALS['ran_booster_test_capabilities'] );
	}

	private function reset_globals(): void {
		$_POST = array();
		$_GET  = array();
		unset(
			$GLOBALS['ran_booster_test_environment_type'],
			$GLOBALS['ran_booster_general_preference_raw'],
			$GLOBALS['ran_booster_general_preference_cached_option'],
			$GLOBALS['ran_booster_activity_options']
		);
		( new \ReflectionProperty( PackageSourceGate::class, 'logged_unreadable' ) )->setValue( null, array() );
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
		$coordinator = $this->make_coordinator();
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
		self::assertArrayHasKey( 'ran_booster_repository_branch_check', $query );
		self::assertNotFalse(
			wp_verify_nonce( $query['_ran_booster_repository_branch_nonce'] ?? '', PackageAdminController::repository_branch_check_action( $saved, $type ) )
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
		$providers = new ProviderRegistry( array( $this->make_provider( default_branch: 'main' ) ) );

		// Stored on 'develop'; blank branch resolves to 'main' -> first submit requires signed confirmation, second installs pinned.
		$plugin_diff      = $this->plugin( branch: 'develop' );
		$plugins_diff     = $this->make_plugin_repo( $plugin_diff );
		$coordinator_diff = $this->make_coordinator();
		$dashboard_diff   = $this->dashboard( $coordinator_diff, $plugin_diff, plugins: $plugins_diff );
		$controller_diff  = $this->controller( $plugins_diff, $coordinator_diff, $providers );
		$blank_input      = $this->edit_input(
			'plugin',
			array(
				'branch'          => '',
				'expected_branch' => 'develop',
			)
		);

		self::assertFalse( $controller_diff->manage( $dashboard_diff, 'edit-plugin', $blank_input, true ) );
		self::assertSame( 0, $coordinator_diff->calls );
		self::assertSame( 'develop', $plugin_diff->get_branch() );
		$confirm = PackageAdminController::take_branch_field_result( 'edit:plugin' );
		self::assertIsArray( $confirm );
		self::assertSame( 'switch_confirm', $confirm['mode'] );
		self::assertSame( 'main', $confirm['data']['target_branch'] );

		$redirect_diff = $controller_diff->manage(
			$dashboard_diff,
			'edit-plugin',
			$blank_input + array(
				'confirm_branch_switch'         => '1',
				'confirmed_branch'              => (string) $confirm['data']['target_branch'],
				'confirmed_commit'              => (string) $confirm['data']['commit'],
				'confirmed_subdirectory'        => (string) $confirm['data']['subdirectory'],
				'confirmed_branch_switch_nonce' => (string) $confirm['data']['confirm_nonce'],
			),
			true
		);
		self::assertIsString( $redirect_diff );
		self::assertSame( 1, $coordinator_diff->calls );
		self::assertSame( self::DEFAULT_COMMIT, $coordinator_diff->last_command?->selected_commit );
		self::assertSame( 'main', $plugin_diff->get_branch() );
		self::assertSame( 'edit-installed', $this->redirect_query( $redirect_diff )['ran_booster_result'] );

		// Stored on 'main'; blank branch resolves to 'main' -> unchanged, no reinstall.
		$plugin_same      = $this->plugin( branch: 'main' );
		$plugins_same     = $this->make_plugin_repo( $plugin_same );
		$coordinator_same = $this->make_coordinator();
		$redirect_same    = $this->controller( $plugins_same, $coordinator_same, $providers )->manage(
			$this->dashboard( $coordinator_same, $plugin_same, plugins: $plugins_same ),
			'edit-plugin',
			$this->edit_input( 'plugin', array( 'branch' => '' ) ),
			true
		);
		self::assertIsString( $redirect_same );
		self::assertSame( 0, $coordinator_same->calls );
		self::assertSame( 'edit', $this->redirect_query( $redirect_same )['ran_booster_result'] );
	}

	public function test_unchanged_branch_subdirectory_only_and_release_managed_edits_never_trigger_branch_install(): void {
		$coordinator = $this->make_coordinator();
		$redirect    = $this->post_plugin_edit(
			$this->dashboard( $coordinator, $this->plugin() ),
			array(
				'branch'            => 'main',
				'deployment_policy' => DeploymentPolicy::AUTOMATIC->value,
			)
		);
		self::assertIsString( $redirect );
		self::assertSame( 0, $coordinator->calls );
		self::assertSame( 'edit', $this->redirect_query( $redirect )['ran_booster_result'] );

		$subdir_plugin      = $this->plugin( branch: 'main', subdirectory: 'packages/old' );
		$subdir_plugins     = $this->make_plugin_repo( $subdir_plugin );
		$subdir_coordinator = $this->make_coordinator();
		self::assertIsString(
			$this->post_plugin_edit(
				$this->dashboard( $subdir_coordinator, $subdir_plugin, plugins: $subdir_plugins ),
				array(
					'subdirectory'          => 'packages/new',
					'expected_subdirectory' => 'packages/old',
				)
			)
		);
		self::assertSame( 1, $subdir_plugins->edit_calls );
		self::assertSame( 0, $subdir_coordinator->calls );
		self::assertSame( 'packages/new', $subdir_plugin->get_subdirectory() );

		$release_plugin = $this->plugin();
		$release_plugin->set_source( PackageSource::RELEASE_ASSET, 2 );
		$release_coordinator = $this->make_coordinator();
		$release_redirect    = $this->post_plugin_edit(
			$this->dashboard( $release_coordinator, $release_plugin, $this->theme( 'other', 'R_other' ) ),
			array(
				'branch'                   => 'develop',
				'expected_source'          => PackageSource::RELEASE_ASSET->value,
				'expected_source_revision' => '2',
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
		$plugins     = $this->make_plugin_repo( $plugin );
		$coordinator = $this->make_coordinator();
		$dashboard   = $this->dashboard( $coordinator, $plugin, plugins: $plugins );

		self::assertFalse( $this->post_plugin_edit( $dashboard, $overrides ) );
		self::assertSame( 0, $coordinator->calls );
		self::assertSame( 0, $plugins->edit_calls );
		self::assertSame( 'main', $plugin->get_branch() );
		self::assertSame( $expected_policy, $plugin->get_deployment_policy() );
		self::assertSame( 'ran_booster_refused_policy_blocked', $dashboard->messages[0]['code'] );
	}

	public function test_branch_change_enabling_disabled_to_manual_installs_new_branch_and_commits_both(): void {
		$plugin = $this->plugin();
		$plugin->set_deployment_policy( DeploymentPolicy::DISABLED );
		$coordinator = $this->make_coordinator();
		$redirect    = $this->post_plugin_edit(
			$this->dashboard( $coordinator, $plugin ),
			array(
				'branch'                     => 'develop',
				'deployment_policy'          => DeploymentPolicy::MANUAL->value,
				'expected_deployment_policy' => DeploymentPolicy::DISABLED->value,
			)
		);

		self::assertIsString( $redirect );
		self::assertSame( 1, $coordinator->calls );
		self::assertSame( 'develop', $plugin->get_branch() );
		self::assertSame( DeploymentPolicy::MANUAL, $plugin->get_deployment_policy() );
	}

	public function test_paused_branch_sources_refuse_branch_change_and_emit_warning_not_error_on_reinstall(): void {
		$this->pause_branch_sources();

		$plugin      = $this->plugin();
		$plugins     = $this->make_plugin_repo( $plugin );
		$coordinator = $this->make_coordinator();
		$dashboard   = $this->dashboard( $coordinator, $plugin, plugins: $plugins );
		self::assertFalse( $this->post_plugin_edit( $dashboard, array( 'branch' => 'develop' ) ) );
		self::assertSame( 0, $coordinator->calls );
		self::assertSame( 0, $plugins->edit_calls );
		self::assertSame( 'main', $plugin->get_branch() );
		self::assertSame( 'warning', $dashboard->messages[0]['type'] );
		self::assertSame( 'ran_booster_refused_source_paused', $dashboard->messages[0]['code'] );
		self::assertStringContainsString( 'No files were changed.', $dashboard->messages[0]['message'] );

		$paused           = new DeploymentCheckFailure( 'source_paused', 'Paused.' );
		$edit_coordinator = $this->make_coordinator( failure: $paused );
		$edit_dashboard   = $this->dashboard( $edit_coordinator, $this->plugin() );
		self::assertFalse( $this->post_plugin_edit( $edit_dashboard, array( 'reinstall_after_save' => '1' ) ) );
		self::assertSame( 1, $edit_coordinator->calls );
		self::assertCount( 2, $edit_dashboard->messages );
		self::assertSame( 'info', $edit_dashboard->messages[0]['type'] );
		self::assertSame( 'warning', $edit_dashboard->messages[1]['type'] );
		self::assertSame( 'ran_booster_refused_source_paused', $edit_dashboard->messages[1]['code'] );
		self::assertSame( 'package_update_failed', $edit_dashboard->messages[1]['feedback'] );

		$list_coordinator = $this->make_coordinator( failure: $paused );
		$list_dashboard   = $this->dashboard( $list_coordinator, $this->plugin() );
		self::assertFalse( $list_dashboard->post_package_operation( 'update-plugin', $this->edit_input( 'plugin' ) ) );
		self::assertSame( 1, $list_coordinator->calls );
		self::assertCount( 1, $list_dashboard->messages );
		self::assertSame( 'warning', $list_dashboard->messages[0]['type'] );
		self::assertSame( 'ran_booster_refused_source_paused', $list_dashboard->messages[0]['code'] );
	}

	public function test_saved_reinstall_refusal_clears_attempted_submission_while_failed_edit_keeps_it(): void {
		$this->pause_branch_sources();
		$GLOBALS['ran_booster_test_capabilities'] = array( 'manage_options' => true );
		$providers                                = new ProviderRegistry( array( $this->make_provider() ) );
		$_GET                                     = array( 'package' => 'example/example.php' );

		$cases = array(
			array(
				$this->make_coordinator( failure: new DeploymentCheckFailure( 'source_paused', 'Paused.' ) ),
				array(
					'action'               => 'edit-plugin',
					'reinstall_after_save' => '1',
				),
				array(
					'provider_unavailable'  => false,
					'submitted_action'      => '',
					'package_advanced_open' => false,
					'branch_value'          => 'main',
					'subdirectory_value'    => '',
					'deployment_policy'     => DeploymentPolicy::MANUAL->value,
				),
			),
			array(
				$this->make_coordinator(),
				array(
					'action'            => 'edit-plugin',
					'branch'            => 'develop',
					'subdirectory'      => 'packages/attempted',
					'deployment_policy' => DeploymentPolicy::AUTOMATIC->value,
				),
				array(
					'provider_unavailable'  => false,
					'submitted_action'      => 'edit-plugin',
					'package_advanced_open' => true,
					'branch_value'          => 'develop',
					'subdirectory_value'    => 'packages/attempted',
					'deployment_policy'     => DeploymentPolicy::AUTOMATIC->value,
				),
			),
		);

		foreach ( $cases as [ $coordinator, $overrides, $expected_projection ] ) {
			$dashboard            = $this->dashboard( $coordinator, $this->plugin(), providers: $providers );
			$input                = $this->edit_input( 'plugin', $overrides );
			$_POST['ran_booster'] = $input;
			self::assertFalse( $dashboard->post_package_operation( 'edit-plugin', $input ) );
			$dashboard->get_plugins();
			$projection = $dashboard->last_rendered_data['package_edit_projection'] ?? null;
			self::assertIsArray( $projection );
			foreach ( $expected_projection as $key => $value ) {
				self::assertSame( $value, $projection[ $key ] ?? null, $key );
			}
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

		self::assertFalse( $this->post_plugin_edit( $dashboard, array( 'branch' => 'develop' ) ) );
		self::assertSame( 1, $coordinator->calls );
		self::assertSame( 'main', $plugin->get_branch() );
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
		$occupied    = false;
		$lock        = $this->make_updater_lock(
			is_occupied: static function () use ( &$occupied ): bool {
				return $occupied;
			}
		);
		$coordinator = $this->failed_coordinator(
			$outcome_code,
			str_repeat( 'e', 32 ),
			on_execute: $lock_busy_during_restore
				? static function () use ( &$occupied ): void {
					$occupied = true;
				}
				: null
		);
		$dashboard   = $this->dashboard( $coordinator, $plugin, lock: $lock );

		$result = $this->post_plugin_edit(
			$dashboard,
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
		);

		self::assertFalse( $result );
		self::assertSame( 'main', $plugin->get_branch() );
		self::assertSame( 'cred-old', $plugin->get_credential_id() );
		self::assertSame( 'packages/old', $plugin->get_subdirectory() );
		self::assertSame( DeploymentPolicy::AUTOMATIC, $plugin->get_deployment_policy() );
		self::assertSame( 'package_update_failed', $dashboard->messages[0]['feedback'] );
	}

	public function test_thrown_deployment_storage_failure_and_concurrent_edits_preserve_integrity(): void {
		// 1. Storage contention restores stored branch with 409.
		$plugin_contention = $this->plugin();
		self::assertFalse(
			$this->post_plugin_edit(
				$this->dashboard( $this->make_coordinator( failure: DeploymentStorageFailure::contention( self::running_attempt_row( 9, 'a' ) ) ), $plugin_contention ),
				array( 'branch' => 'develop' )
			)
		);
		self::assertSame( 'main', $plugin_contention->get_branch() );
		self::assertSame( 409, $GLOBALS['ran_booster_test_status_header'] );

		// 2. Concurrent revision bump during failed deploy is not clobbered by rollback.
		$plugin_rev      = $this->plugin();
		$coordinator_rev = $this->failed_coordinator(
			DeploymentOutcome::CODE_PROVIDER_FAILED,
			str_repeat( 'b', 32 ),
			on_execute: static function () use ( $plugin_rev ): void {
				$plugin_rev->set_repository( new ManagedRepository( 'gh', 'owner/example', 'R_example', 'hotfix' ) );
				$plugin_rev->set_source( PackageSource::BRANCH, 9 );
			}
		);
		self::assertFalse( $this->post_plugin_edit( $this->dashboard( $coordinator_rev, $plugin_rev ), array( 'branch' => 'develop' ) ) );
		self::assertSame( 'hotfix', $plugin_rev->get_branch() );

		// 3. Concurrent policy-only save (same source_revision) is not clobbered and logs conflict.
		$correlation = str_repeat( 'c', 32 );
		$plugin_pol  = $this->plugin( branch: 'main' );
		$plugin_pol->set_deployment_policy( DeploymentPolicy::AUTOMATIC );
		$plugins_pol     = $this->make_plugin_repo( $plugin_pol );
		$coordinator_pol = $this->failed_coordinator(
			DeploymentOutcome::CODE_DEPLOYMENT_SNAPSHOT_CHANGED,
			$correlation,
			on_execute: static function () use ( $plugin_pol ): void {
				$plugin_pol->set_deployment_policy( DeploymentPolicy::DISABLED );
			}
		);

		[ $result, $lines ] = $this->post_edit_capturing_logs(
			$this->dashboard( $coordinator_pol, $plugin_pol, plugins: $plugins_pol ),
			array(
				'branch'                     => 'develop',
				'deployment_policy'          => DeploymentPolicy::AUTOMATIC->value,
				'expected_deployment_policy' => DeploymentPolicy::AUTOMATIC->value,
			)
		);
		self::assertFalse( $result );
		self::assertSame( 1, $plugins_pol->edit_calls );
		self::assertSame( DeploymentPolicy::DISABLED, $plugin_pol->get_deployment_policy() );
		self::assertSame( 'develop', $plugin_pol->get_branch() );
		$conflict_lines = self::matching_log_lines( $lines, 'branch_change_rollback_skipped_conflict' );
		self::assertCount( 1, $conflict_lines );
		self::assertStringContainsString( $correlation, $conflict_lines[0] );
	}

	public function test_provider_failure_stale_form_and_reinstall_after_save_contracts(): void {
		// 1. Provider 401 during resolve leaves stored branch unchanged.
		$plugin_401      = $this->plugin();
		$plugins_401     = $this->make_plugin_repo( $plugin_401 );
		$coordinator_401 = $this->make_coordinator();
		$dashboard_401   = $this->dashboard( $coordinator_401, $plugin_401, plugins: $plugins_401 );
		$providers_401   = new ProviderRegistry( array( $this->make_provider( fail_archive: new \RuntimeException( 'Unauthorized', 401 ) ) ) );
		self::assertFalse( $this->controller( $plugins_401, $coordinator_401, $providers_401 )->manage( $dashboard_401, 'edit-plugin', $this->edit_input( 'plugin', array( 'branch' => 'develop' ) ), true ) );
		self::assertSame( 0, $coordinator_401->calls );
		self::assertSame( 'main', $plugin_401->get_branch() );
		self::assertSame( 'ran_booster_repository_error', $dashboard_401->messages[0]['code'] );

		// 2. Stale expected_branch returns 409 conflict without deploying.
		$plugin_stale      = $this->plugin( branch: 'main' );
		$coordinator_stale = $this->make_coordinator();
		$dashboard_stale   = $this->dashboard( $coordinator_stale, $plugin_stale );
		self::assertFalse(
			$this->post_plugin_edit(
				$dashboard_stale,
				array(
					'branch'          => 'develop',
					'expected_branch' => 'other-branch',
				)
			)
		);
		self::assertSame( 0, $coordinator_stale->calls );
		self::assertSame( 'main', $plugin_stale->get_branch() );
		self::assertSame( 409, $GLOBALS['ran_booster_test_status_header'] );
		self::assertSame( 'ran_booster_package_edit_conflict', $dashboard_stale->messages[0]['code'] );

		// 3. Reinstall after save with changed branch deploys once and redirects with 'update'; failure restores branch with single error notice.
		$reinstall_overrides = array(
			'branch'               => 'develop',
			'reinstall_after_save' => '1',
		);
		$plugin_ok           = $this->plugin();
		$coordinator_ok      = $this->make_coordinator();
		$redirect            = $this->post_plugin_edit( $this->dashboard( $coordinator_ok, $plugin_ok ), $reinstall_overrides );
		self::assertIsString( $redirect );
		self::assertSame( 1, $coordinator_ok->calls );
		self::assertSame( 'develop', $plugin_ok->get_branch() );
		$reinstall_query = $this->redirect_query( $redirect );
		self::assertSame( 'update', $reinstall_query['ran_booster_result'] );
		self::assertArrayNotHasKey( 'ran_booster_repository_branch_check', $reinstall_query );

		$plugin_fail      = $this->plugin();
		$coordinator_fail = $this->failed_coordinator( DeploymentOutcome::CODE_PROVIDER_FAILED, str_repeat( 'd', 32 ) );
		$dashboard_fail   = $this->dashboard( $coordinator_fail, $plugin_fail );
		self::assertFalse( $this->post_plugin_edit( $dashboard_fail, $reinstall_overrides ) );
		self::assertSame( 1, $coordinator_fail->calls );
		self::assertSame( 'main', $plugin_fail->get_branch() );
		self::assertCount( 1, $dashboard_fail->messages );
		self::assertSame( 'error', $dashboard_fail->messages[0]['type'] );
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
		$plugins     = $this->make_plugin_repo( $plugin );
		$coordinator = $this->failed_coordinator( $outcome_code, str_repeat( '7', 32 ) );
		$dashboard   = $this->dashboard( $coordinator, $plugin, plugins: $plugins );

		self::assertFalse( $this->post_plugin_edit( $dashboard, array( 'branch' => 'develop' ) ) );
		self::assertSame( 1, $coordinator->calls );
		self::assertSame( 1, $plugins->edit_calls );
		self::assertSame( 'develop', $plugin->get_branch() );
		self::assertStringContainsString( str_repeat( '7', 32 ), $dashboard->messages[0]['message'] );
		self::assertStringNotContainsString( 'could not restore the previous stored branch', $dashboard->messages[0]['message'] );
	}

	/** @return array<string, array{0: \Throwable, 1: bool, 2: ?string}> */
	public static function uncertain_deploy_throw_cases(): array {
		return array(
			'left_running storage failure'        => array( DeploymentStorageFailure::left_running( self::running_attempt_row( 14, '8' ) ), false, str_repeat( '8', 32 ) ),
			'activity listener runtime exception' => array( new \RuntimeException( 'Activity listener failed after install.' ), false, null ),
			'storage inconsistent after deploy'   => array( DeploymentStorageFailure::inconsistent(), false, null ),
			'post-admission check failure'        => array( new DeploymentCheckFailure( DeploymentOutcome::CODE_DEPLOYMENT_SNAPSHOT_CHANGED, 'The managed package changed after this form was opened.' ), true, null ),
			'post-admission credential ref'       => array( new CredentialShapedRef(), true, null ),
			'post-admission storage contention'   => array( DeploymentStorageFailure::contention( self::running_attempt_row( 19, '5' ) ), true, null ),
		);
	}

	#[DataProvider( 'uncertain_deploy_throw_cases' )]
	public function test_uncertain_or_post_admission_deploy_throw_never_rolls_back_and_logs_skipped_event(
		\Throwable $thrown,
		bool $admitted,
		?string $expected_correlation
	): void {
		$plugin    = $this->plugin( branch: 'main' );
		$plugins   = $this->make_plugin_repo( $plugin );
		$dashboard = $this->dashboard( $this->make_coordinator( failure: $thrown, admitted: $admitted ), $plugin, plugins: $plugins );

		[ $result, $lines ] = $this->post_edit_capturing_logs( $dashboard, array( 'branch' => 'develop' ) );

		self::assertFalse( $result );
		self::assertSame( 1, $plugins->edit_calls );
		self::assertSame( 'develop', $plugin->get_branch() );
		$skipped = self::matching_log_lines( $lines, 'branch_change_rollback_skipped_uncertain' );
		self::assertCount( 1, $skipped );
		if ( null !== $expected_correlation ) {
			self::assertStringContainsString( $expected_correlation, $skipped[0] );
		}
	}

	public function test_allowlisted_pre_mutation_check_failure_from_deploy_still_rolls_back(): void {
		$plugin    = $this->plugin( branch: 'main' );
		$plugins   = $this->make_plugin_repo( $plugin );
		$dashboard = $this->dashboard(
			$this->make_coordinator( failure: new DeploymentCheckFailure( DeploymentOutcome::CODE_DEPLOYMENT_SNAPSHOT_CHANGED, 'The managed package changed after this form was opened.' ) ),
			$plugin,
			plugins: $plugins
		);

		[ $result, $lines ] = $this->post_edit_capturing_logs( $dashboard, array( 'branch' => 'develop' ) );

		self::assertFalse( $result );
		self::assertSame( 2, $plugins->edit_calls );
		self::assertSame( 'main', $plugin->get_branch() );
		self::assertSame( 'ran_booster_refused_deployment_snapshot_changed', $dashboard->messages[0]['code'] );
		self::assertNotSame( array(), self::matching_log_lines( $lines, 'branch_change_rollback_restored' ) );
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
		$plugins     = $this->make_plugin_repo( $plugin );
		$lock        = $this->make_updater_lock(
			fail_release: ! $throw_on_release,
			release_exception: $throw_on_release ? new \RuntimeException( 'lock store unavailable' ) : null
		);
		$coordinator = $this->make_coordinator();

		[ $result, $lines ] = $this->post_edit_capturing_logs(
			$this->dashboard( $coordinator, $plugin, plugins: $plugins, lock: $lock ),
			array( 'branch' => 'develop' )
		);

		self::assertFalse( $result );
		self::assertSame( 0, $coordinator->calls );
		self::assertSame( 2, $plugins->edit_calls );
		self::assertSame( 'main', $plugin->get_branch() );
		self::assertNotSame( array(), self::matching_log_lines( $lines, 'branch_change_rollback_restored' ) );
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
		$plugin    = $this->plugin( branch: 'main' );
		$plugins   = $this->make_plugin_repo( $plugin, static fn ( int $call ): ?PackageMutationResult => 2 === $call ? $rollback_result : null );
		$dashboard = $this->dashboard( $this->failed_coordinator( $outcome_code, $correlation ), $plugin, plugins: $plugins );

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
		$lookups     = 0;
		$provider    = $this->make_provider( default_branch: 'main', lookups: $lookups );
		$plugin      = $this->plugin( branch: $stored_branch );
		$plugins     = $this->make_plugin_repo( $plugin );
		$coordinator = $this->make_coordinator();
		$dashboard   = $this->dashboard( $coordinator, $plugin, plugins: $plugins );

		self::assertFalse(
			$this->controller( $plugins, $coordinator, new ProviderRegistry( array( $provider ) ) )->manage(
				$dashboard,
				'edit-plugin',
				$this->edit_input( 'plugin', $overrides ),
				true
			)
		);
		self::assertSame( $expected_lookups, $lookups );
		self::assertSame( 0, $plugins->edit_calls );
		self::assertSame( 0, $coordinator->calls );
		self::assertSame( $stored_branch, $plugin->get_branch() );
		self::assertSame( 'ran_booster_branch_change_updates_disabled', $dashboard->messages[0]['code'] );
		if ( $check_status_and_copy ) {
			self::assertSame( 400, $GLOBALS['ran_booster_test_status_header'] );
			self::assertStringContainsString( 'Updates are set to Disabled', $dashboard->messages[0]['message'] );
		}
	}

	public function test_presenter_preview_summaries_subdirectory_normalization_and_edit_view_escaping(): void {
		foreach ( array(
			array( 'develop', 'a1b2c3d', null, 'Saving installs the develop branch now, replacing main @ a1b2c3d.' ),
			array( 'develop', null, null, 'Saving installs the develop branch now, replacing main.' ),
			array( '', 'a1b2c3d', null, "Saving installs the repository's default branch now, replacing main @ a1b2c3d." ),
			array( '', null, null, "Saving installs the repository's default branch now, replacing main." ),
		) as [ $target_branch, $commit, $blocked, $expected ] ) {
			self::assertSame( $expected, PackagePagePresenter::branch_change_preview_summary( $target_branch, 'main', $commit, $blocked ) );
		}

		foreach ( array(
			'disabled'     => 'Updates are set to Disabled',
			'paused'       => 'Branch updates are paused by a site setting',
			'working_copy' => 'version-controlled working copy',
		) as $reason => $expected_copy ) {
			self::assertStringContainsString( $expected_copy, PackagePagePresenter::branch_change_preview_summary( 'develop', 'main', 'a1b2c3d', $reason ) );
		}

		foreach ( array(
			''                 => '',
			'   '              => '',
			'  packages/app/ ' => 'packages/app',
			'/'                => '/',
			'/packages/app/'   => '/packages/app/',
			'packages/app//'   => 'packages/app/',
		) as $raw => $expected ) {
			self::assertSame( $expected, PackagePagePresenter::normalize_preview_subdirectory( $raw ) );
		}
		self::assertSame( 'Saving updates the subdirectory to packages/app. It takes effect on the next deploy.', PackagePagePresenter::subdirectory_change_preview_summary( '  packages/app/  ' ) );
		self::assertSame( 'Saving updates the subdirectory to the repository root. It takes effect on the next deploy.', PackagePagePresenter::subdirectory_change_preview_summary( '   ' ) );

		// Edit view escapes untrusted subdirectory input and suppresses branch preview for Releases or unavailable provider.
		$presenter = PackagePagePresenter::plugin();
		$escaped   = $this->render_edit_view(
			$presenter,
			$this->plugin( branch: 'main', subdirectory: null ),
			array(
				'branch'       => 'main',
				'subdirectory' => 'a & b',
			)
		);
		self::assertStringContainsString( 'Saving updates the subdirectory to a &amp; b. It takes effect on the next deploy.', $escaped );
		self::assertStringNotContainsString( 'Saving updates the subdirectory to a & b.', $escaped );

		$release_pkg = $this->plugin( branch: 'main' );
		$release_pkg->set_source( PackageSource::RELEASE_ASSET, 2 );
		self::assertStringNotContainsString( 'id="ran-booster-branch-change-preview"', $this->render_edit_view( $presenter, $release_pkg ) );
		self::assertStringNotContainsString( 'id="ran-booster-branch-change-preview"', $this->render_edit_view( $presenter, $this->plugin(), array( 'branch' => 'develop' ), provider_available: false ) );
	}

	private function pause_branch_sources(): void {
		$GLOBALS['ran_booster_test_environment_type']  = 'production';
		$GLOBALS['ran_booster_general_preference_raw'] = \RAN\Settings\maybe_serialize( array() );
		( new \ReflectionProperty( PackageSourceGate::class, 'logged_unreadable' ) )->setValue( null, array() );
	}

	/**
	 * @param array{status: 'succeeded'|'failed', correlation_id: string, outcome_code: string}|null $result
	 * @param (\Closure(PackageOperation): void)|null                                                $on_execute
	 * @return DeploymentCoordinator&object{calls: int, last_command: ?PackageOperation}
	 */
	private function make_coordinator(
		?array $result = null,
		?\Throwable $failure = null,
		bool $admitted = false,
		?\Closure $on_execute = null
	): DeploymentCoordinator {
		$result ??= array(
			'status'         => 'succeeded',
			'correlation_id' => '0123456789abcdef0123456789abcdef',
			'outcome_code'   => DeploymentOutcome::CODE_DEPLOYED,
		);

		return new class( $result, $failure, $admitted, $on_execute ) extends DeploymentCoordinator {
			public int $calls                      = 0;
			public ?PackageOperation $last_command = null;

			/**
			 * @param array{status: 'succeeded'|'failed', correlation_id: string, outcome_code: string} $result
			 * @param (\Closure(PackageOperation): void)|null                                           $on_execute
			 */
			public function __construct(
				private readonly array $result,
				private readonly ?\Throwable $failure,
				private readonly bool $admitted,
				private readonly ?\Closure $on_execute
			) {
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
		};
	}

	/**
	 * @param (\Closure(PackageOperation): void)|null $on_execute
	 * @return DeploymentCoordinator&object{calls: int, last_command: ?PackageOperation}
	 */
	private function failed_coordinator( string $outcome_code, string $correlation_id, ?\Closure $on_execute = null ): DeploymentCoordinator {
		return $this->make_coordinator(
			result: array(
				'status'         => 'failed',
				'correlation_id' => $correlation_id,
				'outcome_code'   => $outcome_code,
			),
			on_execute: $on_execute
		);
	}

	/** @param array<string, mixed> $overrides */
	private function post_plugin_edit( Dashboard $dashboard, array $overrides = array() ): bool|string {
		return $dashboard->post_package_operation( 'edit-plugin', $this->edit_input( 'plugin', $overrides ) );
	}

	/**
	 * @param array<string, mixed> $overrides
	 * @return array{0: bool|string, 1: list<string>}
	 */
	private function post_edit_capturing_logs( Dashboard $dashboard, array $overrides = array() ): array {
		$this->start_log_capture();
		try {
			return array( $this->post_plugin_edit( $dashboard, $overrides ), $this->captured_log_lines() );
		} finally {
			$this->stop_log_capture();
		}
	}

	/**
	 * @param list<string> $lines
	 * @return list<string>
	 */
	private static function matching_log_lines( array $lines, string $event ): array {
		return array_values( array_filter( $lines, static fn ( string $line ): bool => str_contains( $line, $event ) ) );
	}

	/** @return array{id: int, correlation_id: string, state: string, package_type: string, package_slug: string} */
	private static function running_attempt_row( int $id, string $correlation_char ): array {
		return array(
			'id'             => $id,
			'correlation_id' => str_repeat( $correlation_char, 32 ),
			'state'          => 'running',
			'package_type'   => 'plugin',
			'package_slug'   => 'example',
		);
	}

	/** @param array<string, mixed> $input */
	private static function apply_package_edit( Package $package, array $input ): PackageMutationResult {
		if ( $input['repository'] instanceof ManagedRepository ) {
			$package->set_repository( $input['repository'] );
		}
		if ( is_string( $input['deployment_policy'] ?? null ) ) {
			$package->set_deployment_policy( DeploymentPolicy::from_database( $input['deployment_policy'] ) );
		}
		$package->set_subdirectory( is_string( $input['subdirectory'] ?? null ) ? $input['subdirectory'] : null );
		$package->set_source( $package->get_source(), $package->get_source_revision() + 1 );
		return PackageMutationResult::changed( PackageStorageOperation::UPDATE );
	}

	/**
	 * @param (\Closure(int): ?PackageMutationResult)|null $on_edit
	 * @return PluginRepository&object{package: Plugin, edit_calls: int}
	 */
	private function make_plugin_repo( Plugin $package, ?\Closure $on_edit = null ): PluginRepository {
		$apply = self::apply_package_edit( ... );
		return new class( $package, $apply, $on_edit ) extends PluginRepository {
			public int $edit_calls = 0;

			/**
			 * @param \Closure(Package, array<string, mixed>): PackageMutationResult $apply
			 * @param (\Closure(int): ?PackageMutationResult)|null                   $on_edit
			 */
			public function __construct(
				public Plugin $package,
				private readonly \Closure $apply,
				private readonly ?\Closure $on_edit
			) {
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
				return ( $this->apply )( $this->package, $input );
			}
		};
	}

	/** @return ThemeRepository&object{package: Theme, edit_calls: int} */
	private function make_theme_repo( Theme $package ): ThemeRepository {
		$apply = self::apply_package_edit( ... );
		return new class( $package, $apply ) extends ThemeRepository {
			public int $edit_calls = 0;

			/** @param \Closure(Package, array<string, mixed>): PackageMutationResult $apply */
			public function __construct( public Theme $package, private readonly \Closure $apply ) {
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
				return ( $this->apply )( $this->package, $input );
			}
		};
	}

	/** @param (\Closure(): bool)|null $is_occupied */
	private function make_updater_lock(
		bool $fail_release = false,
		?\Throwable $release_exception = null,
		?\Closure $is_occupied = null
	): WordPressUpdaterLock {
		return new class( $fail_release, $release_exception, $is_occupied ) extends WordPressUpdaterLock {
			/** @param (\Closure(): bool)|null $is_occupied */
			public function __construct(
				private readonly bool $fail_release,
				private readonly ?\Throwable $release_exception,
				private readonly ?\Closure $is_occupied
			) {
			}

			public function acquire( string $owner_operation = WordPressUpdaterLock::DEFAULT_OPERATION ): string {
				unset( $owner_operation );
				if ( null !== $this->is_occupied && ( $this->is_occupied )() ) {
					throw new \RuntimeException( 'The WordPress updater is already running.' );
				}
				return 'branch-change-lock';
			}

			public function release( string $token ): bool {
				if ( null !== $this->release_exception ) {
					throw $this->release_exception;
				}
				return ! $this->fail_release && 'branch-change-lock' === $token;
			}
		};
	}

	private function make_provider( string $default_branch = 'main', ?\Throwable $fail_archive = null, int &$lookups = 0 ): RepositoryProvider {
		return new StubRepositoryProvider(
			metadata: new ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub', 'https://github.com/', 'Owner', admin: new ProviderAdminMetadata( array(), array() ), archive_api_version: 2 ),
			resolve_repository: static function ( RepositoryLookupRequest $request ) use ( $default_branch, &$lookups ): RepositoryDescriptor {
				++$lookups;
				return new RepositoryDescriptor( ProviderCode::parse( 'gh' ), $request->locator, 'example', 'R_example', false, $default_branch, $request->credential_id );
			},
			prepare_archive: static function ( ArchiveRequest $request ) use ( $fail_archive ): PreparedArchive {
				unset( $request );
				if ( null !== $fail_archive ) {
					throw $fail_archive;
				}
				return new ExternalFixturePreparedArchive( 'https://example.test/archive.zip', self::DEFAULT_COMMIT );
			}
		);
	}

	private function controller( PluginRepository $plugins, DeploymentCoordinator $coordinator, ProviderRegistry $providers ): PackageAdminController {
		$themes = $this->make_theme_repo( $this->theme() );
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
		$this->configure_package( $plugin, $provider_repo_id, $branch, $credential_id, $subdirectory );
		return $plugin;
	}

	private function theme(
		string $stylesheet = 'example',
		string $provider_repo_id = 'R_example',
		string $branch = 'main',
		?string $subdirectory = null
	): Theme {
		$theme = new class( $stylesheet ) extends Theme {
			public function __construct( string $stylesheet = '' ) {
				$this->stylesheet = $stylesheet;
				$this->name       = 'Example Theme';
				$this->version    = '1.0.0';
			}
		};
		$this->configure_package( $theme, $provider_repo_id, $branch, '', $subdirectory );
		return $theme;
	}

	private function configure_package( Plugin|Theme $package, string $provider_repo_id, string $branch, string $credential_id, ?string $subdirectory ): void {
		$package->set_repository( new ManagedRepository( 'gh', 'owner/example', $provider_repo_id, $branch, '' !== $credential_id, '' === $credential_id ? null : $credential_id ) );
		$package->set_subdirectory( $subdirectory );
		$package->set_deployment_policy( DeploymentPolicy::MANUAL );
		$package->set_source( PackageSource::BRANCH, 1 );
		$package->set_adoption_token( self::ADOPTION_TOKEN );
	}

	private function service(
		PluginRepository $plugins,
		ThemeRepository $themes,
		DeploymentCoordinator $coordinator,
		?WordPressUpdaterLock $lock = null
	): PackageOperationService {
		$lock          ??= $this->make_updater_lock();
		$database_stub   = $this->createStub( Database::class );
		$source_database = new RepositorySourceGuardDatabase();
		foreach ( array(
			1 => $plugins,
			2 => $themes,
		) as $type => $repository ) {
			if ( ! property_exists( $repository, 'package' ) || ! $repository->package instanceof Package ) {
				continue;
			}
			$package = $repository->package;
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
			$this->createMock( PackageRemovalGateway::class ),
			new DeploymentAttemptRepository( new AttemptRepositoryDatabase(), 'wp_ran_booster_deployment_attempts', database_lifecycle: $database_stub ),
			$lock
		);
		return new PackageOperationService( $plugins, $themes, $coordinator, $removals, $lock, new RepositorySourceGuard( $source_database, $database_stub ) );
	}

	/** @return Dashboard&object{last_rendered_data: array<string, mixed>} */
	private function dashboard(
		DeploymentCoordinator $coordinator,
		?Plugin $plugin = null,
		?Theme $theme = null,
		?PluginRepository $plugins = null,
		?WordPressUpdaterLock $lock = null,
		?ActivityStore $activity_store = null,
		?ProviderRegistry $providers = null
	): Dashboard {
		$plugins ??= $this->make_plugin_repo( $plugin ?? $this->plugin() );
		$themes    = $this->make_theme_repo( $theme ?? $this->theme() );
		$service   = $this->service( $plugins, $themes, $coordinator, $lock );
		$secrets   = new SecretsFile( null, array() );
		$registry  = $providers ?? new ProviderRegistry( array() );

		return new class(
			new Database(),
			$plugins,
			new Booster(),
			$themes,
			new ProviderSettingsPresenter( $registry, $secrets, new CredentialUsageReader() ),
			new TroubleshootingService( new LocalTroubleshootingService( $secrets ), $registry ),
			package_operations: $service,
			providers: $providers,
			activity: $activity_store
		) extends Dashboard {
			/** @var array<string, mixed> */
			public array $last_rendered_data = array();

			/** @param array<string, mixed> $data */
			protected function render( string $view, array $data = array() ): mixed {
				unset( $view );
				$this->last_rendered_data = $data;
				return '';
			}
		};
	}

	/** @return array<string, string> */
	private function redirect_query( string $url ): array {
		$parts = explode( '?', $url, 2 );
		self::assertCount( 2, $parts, 'Expected query string in redirect URL.' );
		$parsed = array();
		parse_str( explode( '#', $parts[1], 2 )[0], $parsed );
		$string_query = array();
		foreach ( $parsed as $key => $value ) {
			if ( is_string( $key ) && is_string( $value ) ) {
				$string_query[ $key ] = $value;
			}
		}
		return $string_query;
	}

	/** @param array<string, mixed>|null $submitted */
	private function render_edit_view(
		PackagePagePresenter $package_view,
		Package $package,
		?array $submitted = null,
		bool $provider_available = true
	): string {
		$registry                          = $provider_available ? new ProviderRegistry( array( $this->make_provider() ) ) : new ProviderRegistry();
		$package_provider_settings         = ( new ProviderSettingsPresenter( $registry, new SecretsFile( null, array() ), new CredentialUsageReader() ) )->build_existing_package_form( 'gh' );
		$package_source                    = $package_view->edit( $package, $package_provider_settings, null, $package->get_source()->value, open_advanced: true )['package_source'];
		$package_source['deployed_commit'] = 'a1b2c3d';
		$package_source['unavailable']     = false;
		$package_working_copy              = false;
		$package_paused                    = false;
		$submitted_package                 = $submitted;
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/edit.php';
		return (string) ob_get_clean();
	}
}
