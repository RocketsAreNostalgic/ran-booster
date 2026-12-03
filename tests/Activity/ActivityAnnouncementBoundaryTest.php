<?php

declare(strict_types=1);

namespace RAN\Tests\Activity;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * Each operation whose completion work follows its stored outcome holds ran_booster_activity_recorded until that
 * work is done (#1049). Behavioural cover lives with the store, worker and credential validation tests.
 */
final class ActivityAnnouncementBoundaryTest extends TestCase {

	/** @return iterable<string, array{class-string, string, string}> */
	public static function boundaries(): iterable {
		yield 'deployment finished log and failure notification' => array( \RAN\Deployment\DeploymentCoordinator::class, 'execute_running', 'ActivityStore::announce_after(' );
		yield 'next worker wakeup' => array( \RAN\Deployment\DeploymentWorker::class, 'run_once', 'ActivityStore::announce_after(' );
		yield 'dashboard action results' => array( \RAN\Dispatcher::class, 'dispatch_post_requests', 'ActivityStore::announce_after(' );
		yield 'dashboard redirect' => array( \RAN\Dispatcher::class, 'redirect_to', 'ActivityStore::announce_held()' );
		yield 'diagnostics response' => array( \RAN\Dispatcher::class, 'respond_to_htmx_diagnostics', 'ActivityStore::announce_held()' );
		yield 'credential validation response' => array( \RAN\Admin\ProviderProfileAdminController::class, 'manage_credential_validation', 'ActivityStore::announce_held()' );
		yield 'branch check result' => array( \RAN\Admin\ProviderSettingsPresenter::class, 'check_package_repository_branch', 'ActivityStore::announce_after(' );
		yield 'release refresh' => array( \RAN\AddOn\ReleaseTracking\NativeReleaseTrackingFacade::class, 'refresh', 'ActivityStore::announce_after(' );
		yield 'release management result' => array( \RAN\Admin\ReleaseManagement\ReleaseManagementControls::class, 'handle_admin_post', 'ActivityStore::announce_after(' );
		yield 'release check after a package save' => array( \RAN\Admin\ReleaseManagement\ReleaseManagementControls::class, 'filter_post_save_release_check', 'ActivityStore::announce_after(' );
		yield 'WordPress update loop' => array( \RAN\WordPress\ManagedReleaseTargetRegistrar::class, 'activity_check_completed', 'ActivityStore::defer( \'update_\' . $loop[1], true )' );
		yield 'webhook inline response' => array( \RAN\Admin\WebhookManagement\WebhookManagementController::class, 'handle_admin_post', 'ActivityStore::announce_held()' );
		yield 'webhook Validate and Repair' => array( \RAN\Admin\WebhookManagement\RepositoryWebhookManagementControls::class, 'handle_admin_post', 'ActivityStore::announce_after(' );
		yield 'received webhook response' => array( \RAN\Webhook\WebhookController::class, 'receive', 'ActivityStore::announce_after(' );
		yield 'Blueprint export record and log line' => array( \RAN\Admin\PortabilityController::class, 'record_export', 'ActivityStore::announce_after(' );
		yield 'Blueprint apply result and response' => array( \RAN\Admin\PortabilityController::class, 'handle_apply', 'ActivityStore::announce_after(' );
		yield 'Portability API adoption result' => array( \RAN\AddOn\Portability\NativePortabilityFacade::class, 'apply', 'ActivityStore::announce_after(' );
		yield 'package branch check result marker and log line' => array( \RAN\Dashboard::class, 'requested_package_repository_branch_check', 'ActivityStore::announce_after(' );
		yield 'package release save check marker and log line' => array( \RAN\Dashboard::class, 'requested_package_release_save_check', 'ActivityStore::announce_after(' );
	}

	/** @param class-string $class_name */
	#[DataProvider( 'boundaries' )]
	public function test_completion_work_holds_the_activity_action( string $class_name, string $method, string $call ): void {
		$reflection = new ReflectionMethod( $class_name, $method );
		$file       = $reflection->getFileName();
		self::assertIsString( $file );
		$lines = file( $file );
		self::assertIsArray( $lines );
		$start = (int) $reflection->getStartLine();
		$body  = implode( '', array_slice( $lines, $start - 1, (int) $reflection->getEndLine() - $start + 1 ) );

		self::assertStringContainsString( $call, $body );
	}
}
