<?php
/**
 * Unit tests for package operation dashboard failure notices, admission refusals, and error redaction.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\PackageOperation;

use PHPUnit\Framework\Attributes\DataProvider;
use RAN\Deployment\DeploymentCheckFailure;
use RAN\Deployment\DeploymentStorageFailure;
use RAN\Package;
use RAN\PackageOperation;
use RAN\PackageSource;
use RAN\Storage\Database;
use RAN\Storage\RepositorySourceGuard;
use RAN\Tests\Support\RepositorySourceGuardDatabase;

final class PackageOperationFailurePresentationTest extends PackageOperationServiceTestCase {
	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_dashboard_explains_a_rejected_repository_change_without_a_generic_reference(): void {
		foreach (
			array(
				'different repository id' => array( 'gh', 'R_other' ),
				'different provider'      => array( 'bb', 'R_example' ),
			) as $case => [$provider, $repository_id]
		) {
			$dashboard = $this->dashboard( new OperationCoordinator() );
			$input     = $this->input(
				'edit-plugin',
				array(
					'provider'               => $provider,
					'provider_repository_id' => $repository_id,
				)
			);

			self::assertFalse( $dashboard->post_package_operation( 'edit-plugin', $input ), $case );
			self::assertSame( 409, $GLOBALS['ran_booster_test_status_header'], $case );
			self::assertCount( 1, $dashboard->messages, $case );
			self::assertSame( 'error', $dashboard->messages[0]['type'], $case );
			self::assertSame( 'ran_booster_package_repository_change_rejected', $dashboard->messages[0]['code'], $case );
			self::assertSame( 'To use a different Git provider or repository, stop managing this package and connect it again.', $dashboard->messages[0]['message'], $case );
			self::assertStringNotContainsString( 'Reference:', $dashboard->messages[0]['message'], $case );
			unset( $GLOBALS['ran_booster_test_status_header'] );

			$messages = $dashboard->messages;
			require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/notices.php';
			$html = (string) ob_get_clean();
			self::assertStringContainsString( '<div class="notice notice-error inline ran-wp-ui-notice ran-wp-ui-box-sizing is-error" data-feedback-key="package_edit_failed" role="alert"', $html, $case );
			self::assertStringContainsString( '<p>To use a different Git provider or repository, stop managing this package and connect it again.</p>', $html, $case );
		}
	}

	public function test_other_edit_failures_keep_the_generic_reference_notice(): void {
		$plugin = $this->plugin();
		$plugin->set_source( PackageSource::RELEASE_ASSET, 2 );
		$plugin->set_subdirectory( 'packages/example' );
		$dashboard = $this->dashboard( new OperationCoordinator(), $plugin );
		$input     = $this->input(
			'edit-plugin',
			array(
				'expected_source'          => PackageSource::RELEASE_ASSET->value,
				'expected_source_revision' => '2',
				'expected_subdirectory'    => 'packages/example',
			)
		);

		self::assertFalse( $dashboard->post_package_operation( 'edit-plugin', $input ) );
		self::assertSame( 400, $GLOBALS['ran_booster_test_status_header'] );
		self::assertCount( 1, $dashboard->messages );
		self::assertSame( 'ran_booster_manual_action_failed', $dashboard->messages[0]['code'] );
		self::assertStringContainsString( 'Reference: ran_booster_manual_action_failed.', $dashboard->messages[0]['message'] );
		unset( $GLOBALS['ran_booster_test_status_header'] );
	}

	public function test_dashboard_keeps_astale_edit_on_the_form_with_apersistent_conflict(): void {
		$dashboard = $this->dashboard( new OperationCoordinator() );
		$input     = $this->input( 'edit-plugin', array( 'expected_branch' => 'older-branch' ) );

		self::assertFalse( $dashboard->post_package_operation( 'edit-plugin', $input ) );
		self::assertSame( 409, $GLOBALS['ran_booster_test_status_header'] );
		self::assertCount( 1, $dashboard->messages );
		self::assertSame( 'error', $dashboard->messages[0]['type'] );
		self::assertSame( 'ran_booster_package_edit_conflict', $dashboard->messages[0]['code'] );
		self::assertStringContainsString( 'No settings were saved.', $dashboard->messages[0]['message'] );
		self::assertStringContainsString( 'resubmit your attempted changes', $dashboard->messages[0]['message'] );

		unset( $GLOBALS['ran_booster_test_status_header'] );
	}

	public function test_terminal_deployment_failure_returns_only_fixed_safe_data(): void {
		$coordinator         = new OperationCoordinator();
		$coordinator->result = array(
			'status'           => 'failed',
			'correlation_id'   => str_repeat( 'b', 32 ),
			'outcome_code'     => 'provider_failed',
			'provider_message' => 'secret-canary-token',
		);
		$service             = $this->service(
			new OperationPluginRepository( $this->plugin() ),
			new OperationThemeRepository( new OperationTheme( 'example' ) ),
			$coordinator
		);

		self::assertSame(
			array(
				'status'         => 'failed',
				'correlation_id' => str_repeat( 'b', 32 ),
				'outcome_code'   => 'provider_failed',
			),
			$service->execute( PackageOperation::from_input( 'install-plugin', $this->input( 'install-plugin' ) ) )
		);
	}

	public function test_dashboard_keeps_terminal_failure_on_the_form_with_safe_activity_message(): void {
		$coordinator         = new OperationCoordinator();
		$coordinator->result = array(
			'status'           => 'failed',
			'correlation_id'   => str_repeat( 'c', 32 ),
			'outcome_code'     => 'provider_failed',
			'provider_message' => 'secret-canary-token',
		);
		$dashboard           = $this->dashboard( $coordinator );

		self::assertFalse(
			$dashboard->post_package_operation(
				'install-theme',
				$this->input( 'install-theme', array( 'install_another' => '1' ) )
			)
		);
		self::assertCount( 1, $dashboard->messages );
		self::assertSame( 'error', $dashboard->messages[0]['type'] );
		self::assertStringContainsString( 'Git provider could not prepare', $dashboard->messages[0]['message'] );
		self::assertStringContainsString( 'panel=logging">Troubleshooting logging</a>', $dashboard->messages[0]['message'] );
		self::assertStringContainsString( 'Activity ID: <code>' . str_repeat( 'c', 32 ) . '</code>.', $dashboard->messages[0]['message'] );
		self::assertStringNotContainsString( 'View deployment activity', $dashboard->messages[0]['message'] );
		self::assertStringNotContainsString( 'secret-canary-token', $dashboard->messages[0]['message'] );

		// When the outcome carries no inline link, Activity ID links to Activity.
		$presenter = new \RAN\Admin\DeploymentAdminPresenter();
		$unlinked  = $presenter->deployment_failure( 'upgrader_failed', str_repeat( 'c', 32 ), 'install-theme', 'Plain failure explanation.' );
		self::assertIsArray( $unlinked );
		self::assertStringContainsString(
			'<a href="https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=troubleshooting&amp;panel=activity">Activity ID</a>: <code>' . str_repeat( 'c', 32 ) . '</code>.',
			$unlinked['message']['message']
		);
	}

	public function test_malformed_deployment_correlation_cannot_fall_through_to_removal_copy(): void {
		$coordinator         = new OperationCoordinator();
		$coordinator->result = array(
			'status'         => 'failed',
			'correlation_id' => 'invalid-correlation',
			'outcome_code'   => 'deletion_failed',
		);
		$dashboard           = $this->dashboard( $coordinator );

		self::assertFalse( $dashboard->post_package_operation( 'update-plugin', $this->input( 'update-plugin' ) ) );
		self::assertSame( 400, $GLOBALS['ran_booster_test_status_header'] );
		self::assertCount( 1, $dashboard->messages );
		self::assertSame( 'ran_booster_manual_action_failed', $dashboard->messages[0]['code'] );
		self::assertStringNotContainsString( 'disabled in Booster', $dashboard->messages[0]['message'] );
		unset( $GLOBALS['ran_booster_test_status_header'] );
	}

	public function test_dashboard_explains_an_already_active_deployment(): void {
		$coordinator          = new OperationCoordinator();
		$coordinator->failure = DeploymentStorageFailure::contention(
			active_attempt: array(
				'id'             => 42,
				'correlation_id' => str_repeat( 'd', 32 ),
				'state'          => 'running',
				'package_type'   => 'plugin',
				'package_slug'   => 'example',
			)
		);
		$dashboard            = $this->dashboard( $coordinator );

		self::assertFalse( $dashboard->post_package_operation( 'update-plugin', $this->input( 'update-plugin' ) ) );
		self::assertSame( 409, $GLOBALS['ran_booster_test_status_header'] );
		self::assertCount( 1, $dashboard->messages );
		self::assertSame( 'info', $dashboard->messages[0]['type'] );
		self::assertSame( 'ran_booster_deployment_active', $dashboard->messages[0]['code'] );
		self::assertArrayNotHasKey( 'feedback', $dashboard->messages[0], 'A running deployment is not a failure.' );
		self::assertStringContainsString( 'plugin example in state running', $dashboard->messages[0]['message'] );
		self::assertStringContainsString( 'attempt=42', $dashboard->messages[0]['message'] );
		self::assertStringContainsString( 'reference=' . str_repeat( 'd', 32 ), $dashboard->messages[0]['message'] );
		unset( $GLOBALS['ran_booster_test_status_header'] );
	}

	public function test_dashboard_tells_the_person_a_started_attempt_was_left_running(): void {
		$coordinator          = new OperationCoordinator();
		$coordinator->failure = DeploymentStorageFailure::left_running(
			array(
				'id'             => 44,
				'correlation_id' => str_repeat( 'f', 32 ),
				'state'          => 'running',
				'package_type'   => 'plugin',
				'package_slug'   => 'example',
			)
		);
		$dashboard            = $this->dashboard( $coordinator );

		self::assertFalse( $dashboard->post_package_operation( 'update-plugin', $this->input( 'update-plugin' ) ) );
		self::assertSame( 409, $GLOBALS['ran_booster_test_status_header'] );
		self::assertCount( 1, $dashboard->messages );
		self::assertSame( 'error', $dashboard->messages[0]['type'] );
		self::assertSame( 'ran_booster_deployment_left_running', $dashboard->messages[0]['code'] );
		self::assertSame( 'package_update_failed', $dashboard->messages[0]['feedback'] );
		self::assertStringContainsString( 'Deployment attempt left running.', $dashboard->messages[0]['message'] );
		self::assertStringContainsString( 'Activity ID: <code>' . str_repeat( 'f', 32 ) . '</code>', $dashboard->messages[0]['message'] );
		self::assertStringContainsString( 'attempt=44', $dashboard->messages[0]['message'] );
		self::assertStringContainsString( 'Reconcile it in Recent Activity', $dashboard->messages[0]['message'] );
		self::assertStringNotContainsString( 'could not safely store', $dashboard->messages[0]['message'] );
		unset( $GLOBALS['ran_booster_test_status_header'] );
	}

	public function test_pre_admission_failure_does_not_claim_an_attempt_was_left_running(): void {
		$coordinator          = new OperationCoordinator();
		$coordinator->failure = new \RuntimeException( 'https://user:token@example.com/private /var/www/secret' );
		$dashboard            = $this->dashboard( $coordinator );

		self::assertFalse( $dashboard->post_package_operation( 'update-plugin', $this->input( 'update-plugin' ) ) );
		self::assertSame( 'ran_booster_manual_action_failed', $dashboard->messages[0]['code'] );
		self::assertSame( 'package_update_failed', $dashboard->messages[0]['feedback'] );
		self::assertStringNotContainsString( 'left running', $dashboard->messages[0]['message'] );
		self::assertStringNotContainsString( 'token', $dashboard->messages[0]['message'] );
		self::assertStringNotContainsString( '/var/www', $dashboard->messages[0]['message'] );
		unset( $GLOBALS['ran_booster_test_status_header'] );
	}

	public function test_dashboard_explains_that_an_unresolved_deployment_is_not_running(): void {
		$coordinator          = new OperationCoordinator();
		$coordinator->failure = DeploymentStorageFailure::contention(
			active_attempt: array(
				'id'             => 43,
				'correlation_id' => str_repeat( 'e', 32 ),
				'state'          => 'needs_attention',
				'package_type'   => 'plugin',
				'package_slug'   => 'example',
			)
		);
		$dashboard            = $this->dashboard( $coordinator );

		self::assertFalse( $dashboard->post_package_operation( 'update-plugin', $this->input( 'update-plugin' ) ) );
		self::assertSame( 409, $GLOBALS['ran_booster_test_status_header'] );
		self::assertSame( 'error', $dashboard->messages[0]['type'] );
		self::assertSame( 'ran_booster_deployment_active', $dashboard->messages[0]['code'] );
		self::assertSame( 'package_update_failed', $dashboard->messages[0]['feedback'] );
		self::assertStringContainsString( 'could not confirm how an earlier deployment of the plugin example ended', $dashboard->messages[0]['message'] );
		self::assertStringContainsString( 'No deployment is currently running', $dashboard->messages[0]['message'] );
		self::assertStringContainsString( 'Check the package and allow another attempt', $dashboard->messages[0]['message'] );
		unset( $GLOBALS['ran_booster_test_status_header'] );
	}

	/** @return array<string, array{\Closure(): \Throwable, string, string}> */
	public static function coded_perform_failures(): array {
		return array(
			'package storage'          => array( static fn (): \Throwable => \RAN\Storage\PackageStorageFailure::write_failed(), 'update-plugin', 'package_update_failed' ),
			'credential-shaped ref'    => array( static fn (): \Throwable => new \RAN\Deployment\CredentialShapedRef(), 'update-theme', 'package_update_failed' ),
			'refused before admission' => array( static fn (): \Throwable => new \RAN\Deployment\DeploymentCheckFailure( 'source_paused', 'Paused.' ), 'install-plugin', 'package_install_failed' ),
		);
	}

	/** @param \Closure(): \Throwable $failure */
	#[DataProvider( 'coded_perform_failures' )]
	public function test_each_failure_caught_by_perform_carries_its_feedback_key( \Closure $failure, string $action, string $feedback ): void {
		$coordinator          = new OperationCoordinator();
		$coordinator->failure = $failure();
		$dashboard            = $this->dashboard( $coordinator );

		self::assertFalse( $dashboard->post_package_operation( $action, $this->input( $action ) ) );
		self::assertCount( 1, $dashboard->messages );
		self::assertSame( $feedback, $dashboard->messages[0]['feedback'] );
		if ( $coordinator->failure instanceof \RAN\Storage\PackageStorageFailure ) {
			self::assertArrayHasKey( 'recovery_required', $dashboard->messages[0]['data'] );
		}
		unset( $GLOBALS['ran_booster_test_status_header'] );
	}

	public function test_an_unlink_and_delete_removal_failure_carries_its_feedback_key(): void {
		$dashboard = $this->dashboard( new OperationCoordinator() );
		$input     = $this->input( 'unlink-delete-plugin', array( 'expected_adoption_token' => 'gh:R_example:22222222-2222-4222-8222-222222222222' ) );

		self::assertFalse( $dashboard->post_package_operation( 'unlink-delete-plugin', $input ) );
		unset( $GLOBALS['ran_booster_test_status_header'] );

		self::assertSame( 'ran_booster_package_removal_stale', $dashboard->messages[0]['code'] );
		self::assertSame( 'package_unlink_delete_failed', $dashboard->messages[0]['feedback'] );
	}

	public function test_dashboard_explains_repository_release_owner_refusal(): void {
		$database       = new RepositorySourceGuardDatabase();
		$database->rows = array(
			(object) array(
				'type'                   => '1',
				'package'                => 'booster-fixture-plugin/booster-fixture-plugin.php',
				'provider'               => 'gh',
				'provider_repository_id' => '1315521150',
				'source'                 => 'release_asset',
			),
		);
		$guard          = new RepositorySourceGuard( $database, $this->createStub( Database::class ) );
		$coordinator    = new OperationCoordinator();
		try {
			$guard->assert_allowed( 'gh', '1315521150', 1, 'branch-fixture', PackageSource::BRANCH );
			self::fail( 'A release-owned repository must refuse another package.' );
		} catch ( \RuntimeException $failure ) {
			$coordinator->failure = $failure;
		}
		$dashboard = $this->dashboard( $coordinator );

		self::assertFalse( $dashboard->post_package_operation( 'install-plugin', $this->input( 'install-plugin', array( 'subdirectory' => 'branch-fixture' ) ) ) );
		self::assertCount( 1, $dashboard->messages );
		self::assertSame( 'ran_booster_repository_source_conflict', $dashboard->messages[0]['code'] );
		self::assertStringContainsString( 'This repository already supplies releases to booster-fixture-plugin/booster-fixture-plugin.php. Additional packages cannot use it.', $dashboard->messages[0]['message'] );
		self::assertStringContainsString( 'switch that package to Branch', $dashboard->messages[0]['message'] );
		self::assertStringNotContainsString( 'ran_booster_manual_action_failed', $dashboard->messages[0]['message'] );
	}

	public function test_a_repeat_install_refused_at_admission_names_the_folder_already_managed_from_the_same_repository(): void {
		$coordinator          = new OperationCoordinator();
		$coordinator->failure = DeploymentStorageFailure::folder_managed();
		$service              = $this->service(
			new OperationPluginRepository( $this->plugin() ),
			new OperationThemeRepository( new OperationTheme( 'example' ) ),
			$coordinator
		);

		$result = $service->execute( PackageOperation::from_input( 'install-plugin', $this->input( 'install-plugin' ) ) );

		self::assertSame( 'already-managed', $result['status'] );
		self::assertInstanceOf( Package::class, $result['package'] ?? null );
	}

	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_a_repeat_install_refused_at_admission_for_another_repository_is_refused_as_already_installed_or_managed(): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		$coordinator          = new OperationCoordinator();
		$coordinator->failure = DeploymentStorageFailure::folder_managed();
		$dashboard            = $this->dashboard( $coordinator, $this->plugin( 'example/example.php', 'R_other' ) );

		self::assertFalse( $dashboard->post_package_operation( 'install-plugin', $this->input( 'install-plugin' ) ) );
		self::assertSame( 400, $GLOBALS['ran_booster_test_status_header'] );
		self::assertCount( 1, $dashboard->messages );
		self::assertSame( 'That plugin or theme is already installed or managed. No package was overwritten.', $dashboard->messages[0]['message'] );
		self::assertStringNotContainsString( 'ran_booster_manual_action_failed', $dashboard->messages[0]['message'] );
		unset( $GLOBALS['ran_booster_test_status_header'] );
	}

	public function test_a_managed_row_whose_package_cannot_be_read_is_still_named_already_installed_or_managed(): void {
		// The refusal says a managed row has the folder; the files may be gone, so there is no package to compare.
		$plugins              = new OperationPluginRepository( $this->plugin() );
		$plugins->unmanaged   = true;
		$coordinator          = new OperationCoordinator();
		$coordinator->failure = DeploymentStorageFailure::folder_managed();
		$service              = $this->service( $plugins, new OperationThemeRepository( new OperationTheme( 'example' ) ), $coordinator );

		$result = $service->execute( PackageOperation::from_input( 'install-plugin', $this->input( 'install-plugin' ) ) );

		self::assertSame( 'failed', $result['status'] );
		self::assertSame( 'package_already_exists', $result['outcome_code'] ?? null );
	}

	public function test_a_failure_that_is_not_the_admission_refusal_is_rethrown_unchanged(): void {
		// A first install that ran and adopted the package, then failed its journal check: the folder is managed now, but this is not a harmless repeat.
		$coordinator          = new OperationCoordinator();
		$failure              = DeploymentStorageFailure::inconsistent();
		$coordinator->failure = $failure;
		$service              = $this->service( new OperationPluginRepository( $this->plugin() ), new OperationThemeRepository( new OperationTheme( 'example' ) ), $coordinator );

		try {
			$service->execute( PackageOperation::from_input( 'install-plugin', $this->input( 'install-plugin' ) ) );
			self::fail( 'An uncertain outcome must not be answered.' );
		} catch ( DeploymentStorageFailure $caught ) {
			self::assertSame( $failure, $caught );
		}
	}

	/** @return iterable<string, array{string}> */
	public static function check_refusal_codes(): iterable {
		foreach ( array( 'deployment_file_mods_disabled', 'policy_blocked', 'deployment_snapshot_changed', 'deployment_release_source_blocked', 'provider_unregistered', 'archive_limit_invalid' ) as $code ) {
			yield $code => array( $code );
		}
	}

	#[DataProvider( 'check_refusal_codes' )]
	public function test_a_deployment_check_refusal_shows_its_own_copy_and_any_other_exception_stays_generic( string $code ): void {
		$coordinator          = new OperationCoordinator();
		$coordinator->failure = new DeploymentCheckFailure( $code, 'Internal detail that is never shown.' );
		$dashboard            = $this->dashboard( $coordinator );

		self::assertFalse( $dashboard->post_package_operation( 'update-plugin', $this->input( 'update-plugin' ) ) );
		self::assertSame( 400, $GLOBALS['ran_booster_test_status_header'] );
		self::assertCount( 1, $dashboard->messages );
		self::assertSame( 'ran_booster_refused_' . $code, $dashboard->messages[0]['code'] );
		self::assertSame( \RAN\Deployment\DeploymentOutcome::message_for_code( $code ), $dashboard->messages[0]['message'] );
		self::assertStringNotContainsString( 'Internal detail', $dashboard->messages[0]['message'] );
		self::assertStringNotContainsString( 'ran_booster_manual_action_failed', $dashboard->messages[0]['message'] );

		$other          = new OperationCoordinator();
		$other->failure = new \RuntimeException( 'Internal detail that is never shown.' );
		$generic        = $this->dashboard( $other );
		self::assertFalse( $generic->post_package_operation( 'update-plugin', $this->input( 'update-plugin' ) ) );
		self::assertStringContainsString( 'Reference: ran_booster_manual_action_failed.', $generic->messages[0]['message'] );
		self::assertStringNotContainsString( 'Internal detail', $generic->messages[0]['message'] );
		unset( $GLOBALS['ran_booster_test_status_header'] );
	}

	public function test_a_multisite_refusal_at_perform_shows_its_closed_copy_without_raw_exception_text(): void {
		$coordinator          = new OperationCoordinator();
		$coordinator->failure = \RAN\Runtime\UnsupportedRuntimeException::multisite();
		$dashboard            = $this->dashboard( $coordinator );

		self::assertFalse( $dashboard->post_package_operation( 'update-plugin', $this->input( 'update-plugin' ) ) );
		self::assertSame( 400, $GLOBALS['ran_booster_test_status_header'] );
		self::assertCount( 1, $dashboard->messages );
		self::assertSame( 'ran_booster_refused_deployment_multisite_unsupported', $dashboard->messages[0]['code'] );
		self::assertSame( \RAN\Deployment\DeploymentOutcome::message_for_code( 'deployment_multisite_unsupported' ), $dashboard->messages[0]['message'] );
		self::assertStringNotContainsString( 'ran_booster_manual_action_failed', $dashboard->messages[0]['message'] );
		self::assertStringNotContainsString( 'Booster managed operations are unavailable', $dashboard->messages[0]['message'] );
		unset( $GLOBALS['ran_booster_test_status_header'] );
	}
}
