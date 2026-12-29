<?php
/**
 * Unit tests for package operation dashboard failure notices, admission refusals, and error redaction.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\PackageOperation;

use Closure;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use RAN\Admin\DeploymentAdminPresenter;
use RAN\Deployment\CredentialShapedRef;
use RAN\Deployment\DeploymentCheckFailure;
use RAN\Deployment\DeploymentOutcome;
use RAN\Deployment\DeploymentStorageFailure;
use RAN\Package;
use RAN\PackageOperation;
use RAN\PackageSource;
use RAN\Plugin;
use RAN\Runtime\UnsupportedRuntimeException;
use RAN\Storage\Database;
use RAN\Storage\PackageStorageFailure;
use RAN\Storage\RepositorySourceGuard;
use RAN\Tests\Support\RepositorySourceGuardDatabase;
use RuntimeException;
use Throwable;

final class PackageOperationFailurePresentationTest extends PackageOperationServiceTestCase {
	#[Before]
	#[After]
	public function reset_status_header(): void {
		unset( $GLOBALS['ran_booster_test_status_header'] );
	}

	/** @param array{status: 'failed'|'succeeded', correlation_id: string, outcome_code: string, provider_message?: string}|null $result */
	private function coordinator( ?Throwable $failure = null, ?array $result = null ): OperationCoordinator {
		$coordinator          = new OperationCoordinator();
		$coordinator->failure = $failure;
		if ( null !== $result ) {
			$coordinator->result = $result;
		}
		return $coordinator;
	}

	/** @return array{status: 'failed', correlation_id: string, outcome_code: string, provider_message?: string} */
	private function failed_result( string $correlation_id, string $outcome_code, ?string $provider_message = null ): array {
		$result = array(
			'status'         => 'failed',
			'correlation_id' => $correlation_id,
			'outcome_code'   => $outcome_code,
		);
		if ( null !== $provider_message ) {
			$result['provider_message'] = $provider_message;
		}
		return $result;
	}

	/**
	 * @param array<string, mixed> $overrides
	 * @param array{status: 'failed'|'succeeded', correlation_id: string, outcome_code: string, provider_message?: string}|null $result
	 * @return array{message: string, type?: mixed, code?: mixed, feedback?: mixed, data?: mixed}
	 */
	private function post_failed_operation( string $action, ?Throwable $failure = null, ?int $expected_status = null, array $overrides = array(), ?array $result = null, ?Plugin $plugin = null, string $context = '' ): array {
		$dashboard = $this->dashboard( $this->coordinator( $failure, $result ), $plugin );
		self::assertFalse( $dashboard->post_package_operation( $action, $this->input( $action, $overrides ) ), $context );
		if ( null !== $expected_status ) {
			self::assertSame( $expected_status, $GLOBALS['ran_booster_test_status_header'], $context );
		}
		self::assertCount( 1, $dashboard->messages, $context );
		self::assertIsArray( $dashboard->messages[0], $context );
		self::assertIsString( $dashboard->messages[0]['message'] ?? null, $context );

		/** @var array{message: string, type?: mixed, code?: mixed, feedback?: mixed, data?: mixed} $message */
		$message = $dashboard->messages[0];
		return $message;
	}

	/**
	 * @param array{status: 'failed'|'succeeded', correlation_id: string, outcome_code: string, provider_message?: string}|null $result
	 * @return array<string, mixed>
	 */
	private function execute_operation( string $action, ?Throwable $failure = null, ?array $result = null, ?OperationPluginRepository $plugins = null ): array {
		$service = $this->service(
			$plugins ?? new OperationPluginRepository( $this->plugin() ),
			new OperationThemeRepository( new OperationTheme( 'example' ) ),
			$this->coordinator( $failure, $result )
		);
		return $service->execute( PackageOperation::from_input( $action, $this->input( $action ) ) );
	}

	/** @return array{id: int, correlation_id: string, state: string, package_type: string, package_slug: string} */
	private function attempt_fixture( int $id, string $correlation_char, string $state = 'running' ): array {
		return array(
			'id'             => $id,
			'correlation_id' => str_repeat( $correlation_char, 32 ),
			'state'          => $state,
			'package_type'   => 'plugin',
			'package_slug'   => 'example',
		);
	}

	/**
	 * @param array{message: string, type?: mixed, code?: mixed, feedback?: mixed, data?: mixed} $notice
	 * @param list<string>                                                                       $contains
	 * @param list<string>                                                                       $omits
	 */
	private static function assert_notice( array $notice, ?string $code = null, ?string $type = null, ?string $feedback = null, array $contains = array(), array $omits = array(), string $context = '' ): void {
		if ( null !== $type ) {
			self::assertSame( $type, $notice['type'] ?? null, $context );
		}
		if ( null !== $code ) {
			self::assertSame( $code, $notice['code'] ?? null, $context );
		}
		if ( null !== $feedback ) {
			self::assertSame( $feedback, $notice['feedback'] ?? null, $context );
		}
		foreach ( $contains as $fragment ) {
			self::assertStringContainsString( $fragment, $notice['message'], $context );
		}
		foreach ( $omits as $fragment ) {
			self::assertStringNotContainsString( $fragment, $notice['message'], $context );
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_dashboard_explains_a_rejected_repository_change_without_a_generic_reference(): void {
		$expected_copy = 'To use a different Git provider or repository, stop managing this package and connect it again.';
		foreach (
			array(
				'different repository id' => array( 'gh', 'R_other' ),
				'different provider'      => array( 'bb', 'R_example' ),
			) as $case => [$provider, $repository_id]
		) {
			$this->reset_status_header();
			$notice = $this->post_failed_operation(
				'edit-plugin',
				expected_status: 409,
				overrides: array(
					'provider'               => $provider,
					'provider_repository_id' => $repository_id,
				),
				context: $case
			);
			self::assert_notice( $notice, 'ran_booster_package_repository_change_rejected', 'error', omits: array( 'Reference:' ), context: $case );
			self::assertSame( $expected_copy, $notice['message'], $case );

			$messages = array( $notice );
			require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/notices.php';
			$html = (string) ob_get_clean();
			self::assertStringContainsString( '<div class="notice notice-error inline ran-wp-ui-notice ran-wp-ui-box-sizing is-error" data-feedback-key="package_edit_failed" role="alert"', $html, $case );
			self::assertStringContainsString( '<p>' . $expected_copy . '</p>', $html, $case );
		}
	}

	public function test_other_edit_failures_keep_the_generic_reference_notice(): void {
		$plugin = $this->plugin();
		$plugin->set_source( PackageSource::RELEASE_ASSET, 2 );
		$plugin->set_subdirectory( 'packages/example' );

		$notice = $this->post_failed_operation(
			'edit-plugin',
			expected_status: 400,
			overrides: array(
				'expected_source'          => PackageSource::RELEASE_ASSET->value,
				'expected_source_revision' => '2',
				'expected_subdirectory'    => 'packages/example',
			),
			plugin: $plugin
		);
		self::assert_notice( $notice, 'ran_booster_manual_action_failed', contains: array( 'Reference: ran_booster_manual_action_failed.' ) );
	}

	public function test_dashboard_keeps_astale_edit_on_the_form_with_apersistent_conflict(): void {
		$notice = $this->post_failed_operation( 'edit-plugin', expected_status: 409, overrides: array( 'expected_branch' => 'older-branch' ) );
		self::assert_notice( $notice, 'ran_booster_package_edit_conflict', 'error', contains: array( 'No settings were saved.', 'resubmit your attempted changes' ) );
	}

	public function test_terminal_deployment_failure_returns_only_fixed_safe_data(): void {
		$correlation_id = str_repeat( 'b', 32 );

		self::assertSame(
			$this->failed_result( $correlation_id, 'provider_failed' ),
			$this->execute_operation( 'install-plugin', result: $this->failed_result( $correlation_id, 'provider_failed', 'secret-canary-token' ) )
		);
	}

	public function test_dashboard_keeps_terminal_failure_on_the_form_with_safe_activity_message(): void {
		$correlation_id = str_repeat( 'c', 32 );
		$notice         = $this->post_failed_operation(
			'install-theme',
			overrides: array( 'install_another' => '1' ),
			result: $this->failed_result( $correlation_id, 'provider_failed', 'secret-canary-token' )
		);
		self::assert_notice(
			$notice,
			type: 'error',
			contains: array( 'Git provider could not prepare', 'panel=logging">Troubleshooting logging</a>', 'Activity ID: <code>' . $correlation_id . '</code>.' ),
			omits: array( 'View deployment activity', 'secret-canary-token' )
		);

		// When the outcome carries no inline link, Activity ID links to Activity.
		$unlinked = ( new DeploymentAdminPresenter() )->deployment_failure( 'upgrader_failed', $correlation_id, 'install-theme', 'Plain failure explanation.' );
		self::assertIsArray( $unlinked );
		self::assertStringContainsString(
			'<a href="https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=troubleshooting&amp;panel=activity">Activity ID</a>: <code>' . $correlation_id . '</code>.',
			$unlinked['message']['message']
		);
	}

	public function test_malformed_deployment_correlation_cannot_fall_through_to_removal_copy(): void {
		$notice = $this->post_failed_operation( 'update-plugin', expected_status: 400, result: $this->failed_result( 'invalid-correlation', 'deletion_failed' ) );
		self::assert_notice( $notice, 'ran_booster_manual_action_failed', omits: array( 'disabled in Booster' ) );
	}

	public function test_dashboard_explains_an_already_active_deployment(): void {
		$notice = $this->post_failed_operation( 'update-plugin', DeploymentStorageFailure::contention( active_attempt: $this->attempt_fixture( 42, 'd' ) ), 409 );
		self::assert_notice( $notice, 'ran_booster_deployment_active', 'info', contains: array( 'plugin example in state running', 'attempt=42', 'reference=' . str_repeat( 'd', 32 ) ) );
		self::assertArrayNotHasKey( 'feedback', $notice, 'A running deployment is not a failure.' );
	}

	public function test_dashboard_tells_the_person_a_started_attempt_was_left_running(): void {
		$notice = $this->post_failed_operation( 'update-plugin', DeploymentStorageFailure::left_running( $this->attempt_fixture( 44, 'f' ) ), 409 );
		self::assert_notice(
			$notice,
			'ran_booster_deployment_left_running',
			'error',
			'package_update_failed',
			array( 'Deployment attempt left running.', 'Activity ID: <code>' . str_repeat( 'f', 32 ) . '</code>', 'attempt=44', 'Reconcile it in Recent Activity' ),
			array( 'could not safely store' )
		);
	}

	public function test_pre_admission_failure_does_not_claim_an_attempt_was_left_running(): void {
		$notice = $this->post_failed_operation( 'update-plugin', new RuntimeException( 'https://user:token@example.com/private /var/www/secret' ) );
		self::assert_notice( $notice, 'ran_booster_manual_action_failed', feedback: 'package_update_failed', omits: array( 'left running', 'token', '/var/www' ) );
	}

	public function test_dashboard_explains_that_an_unresolved_deployment_is_not_running(): void {
		$notice = $this->post_failed_operation( 'update-plugin', DeploymentStorageFailure::contention( active_attempt: $this->attempt_fixture( 43, 'e', 'needs_attention' ) ), 409 );
		self::assert_notice(
			$notice,
			'ran_booster_deployment_active',
			'error',
			'package_update_failed',
			array( 'could not confirm how an earlier deployment of the plugin example ended', 'No deployment is currently running', 'Check the package and allow another attempt' )
		);
	}

	/** @return array<string, array{Closure(): Throwable, string, string}> */
	public static function coded_perform_failures(): array {
		return array(
			'package storage'          => array( static fn (): Throwable => PackageStorageFailure::write_failed(), 'update-plugin', 'package_update_failed' ),
			'credential-shaped ref'    => array( static fn (): Throwable => new CredentialShapedRef(), 'update-theme', 'package_update_failed' ),
			'refused before admission' => array( static fn (): Throwable => new DeploymentCheckFailure( 'source_paused', 'Paused.' ), 'install-plugin', 'package_install_failed' ),
		);
	}

	/** @param Closure(): Throwable $failure */
	#[DataProvider( 'coded_perform_failures' )]
	public function test_each_failure_caught_by_perform_carries_its_feedback_key( Closure $failure, string $action, string $feedback ): void {
		$exception = $failure();
		$notice    = $this->post_failed_operation( $action, $exception );
		self::assert_notice( $notice, feedback: $feedback );
		if ( $exception instanceof PackageStorageFailure ) {
			$data = $notice['data'] ?? null;
			self::assertIsArray( $data );
			self::assertArrayHasKey( 'recovery_required', $data );
		}
	}

	public function test_an_unlink_and_delete_removal_failure_carries_its_feedback_key(): void {
		$notice = $this->post_failed_operation( 'unlink-delete-plugin', overrides: array( 'expected_adoption_token' => 'gh:R_example:22222222-2222-4222-8222-222222222222' ) );
		self::assert_notice( $notice, 'ran_booster_package_removal_stale', feedback: 'package_unlink_delete_failed' );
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
		try {
			$guard->assert_allowed( 'gh', '1315521150', 1, 'branch-fixture', PackageSource::BRANCH );
			self::fail( 'A release-owned repository must refuse another package.' );
		} catch ( RuntimeException $failure ) {
			$notice = $this->post_failed_operation( 'install-plugin', $failure, overrides: array( 'subdirectory' => 'branch-fixture' ) );
		}

		self::assert_notice(
			$notice,
			'ran_booster_repository_source_conflict',
			contains: array(
				'This repository already supplies releases to booster-fixture-plugin/booster-fixture-plugin.php. Additional packages cannot use it.',
				'switch that package to Branch',
			),
			omits: array( 'ran_booster_manual_action_failed' )
		);
	}

	public function test_a_repeat_install_refused_at_admission_names_the_folder_already_managed_from_the_same_repository(): void {
		$result = $this->execute_operation( 'install-plugin', DeploymentStorageFailure::folder_managed() );

		self::assertSame( 'already-managed', $result['status'] );
		self::assertInstanceOf( Package::class, $result['package'] ?? null );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_a_repeat_install_refused_at_admission_for_another_repository_is_refused_as_already_installed_or_managed(): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		$notice = $this->post_failed_operation( 'install-plugin', DeploymentStorageFailure::folder_managed(), 400, plugin: $this->plugin( 'example/example.php', 'R_other' ) );
		self::assert_notice( $notice, omits: array( 'ran_booster_manual_action_failed' ) );
		self::assertSame( 'That plugin or theme is already installed or managed. No package was overwritten.', $notice['message'] );
	}

	public function test_a_managed_row_whose_package_cannot_be_read_is_still_named_already_installed_or_managed(): void {
		// The refusal says a managed row has the folder; the files may be gone, so there is no package to compare.
		$plugins            = new OperationPluginRepository( $this->plugin() );
		$plugins->unmanaged = true;
		$result             = $this->execute_operation( 'install-plugin', DeploymentStorageFailure::folder_managed(), plugins: $plugins );

		self::assertSame( 'failed', $result['status'] );
		self::assertSame( 'package_already_exists', $result['outcome_code'] ?? null );
	}

	public function test_a_failure_that_is_not_the_admission_refusal_is_rethrown_unchanged(): void {
		// A first install that ran and adopted the package, then failed its journal check: the folder is managed now, but this is not a harmless repeat.
		$failure = DeploymentStorageFailure::inconsistent();

		try {
			$this->execute_operation( 'install-plugin', $failure );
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
		$notice = $this->post_failed_operation( 'update-plugin', new DeploymentCheckFailure( $code, 'Internal detail that is never shown.' ), 400 );
		self::assert_notice( $notice, 'ran_booster_refused_' . $code, omits: array( 'Internal detail', 'ran_booster_manual_action_failed' ) );
		self::assertSame( DeploymentOutcome::message_for_code( $code ), $notice['message'] );

		$this->reset_status_header();
		$generic = $this->post_failed_operation( 'update-plugin', new RuntimeException( 'Internal detail that is never shown.' ) );
		self::assert_notice( $generic, contains: array( 'Reference: ran_booster_manual_action_failed.' ), omits: array( 'Internal detail' ) );
	}

	public function test_a_multisite_refusal_at_perform_shows_its_closed_copy_without_raw_exception_text(): void {
		$notice = $this->post_failed_operation( 'update-plugin', UnsupportedRuntimeException::multisite(), 400 );
		self::assert_notice( $notice, 'ran_booster_refused_deployment_multisite_unsupported', omits: array( 'ran_booster_manual_action_failed', 'Booster managed operations are unavailable' ) );
		self::assertSame( DeploymentOutcome::message_for_code( 'deployment_multisite_unsupported' ), $notice['message'] );
	}
}
