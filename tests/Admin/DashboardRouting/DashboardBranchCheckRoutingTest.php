<?php
/**
 * Dashboard repository branch-check execution, caching, subdirectory verification, and post-save check notice tests.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin\DashboardRouting;

use PHPUnit\Framework\Attributes\DataProvider;
use RAN\AddOn\ReleaseTracking\NativeProspectiveReleaseFacade;
use RAN\AddOn\ReleaseTracking\NativeReleaseTrackingFacade;
use RAN\AddOn\ReleaseTracking\ReleaseTrackingEligibility;
use RAN\AddOn\ReleaseTracking\ReleaseTrackingResult;
use RAN\AddOn\ReleaseTracking\ReleaseTrackingStatus;
use RAN\Admin\ReleaseManagement\ReleaseManagementControls;
use RAN\Dashboard;
use RAN\Deployment\DeploymentAttemptRepository;
use RAN\Logging\BoosterLogger;
use RAN\Logging\TemporaryDebugCapture;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\Storage\Database;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\Tests\Admin\Support\GitHubSupplierState;
use RAN\Tests\Support\InMemoryPublicRepositoryLookupProfileStore;
use ReflectionMethod;

final class DashboardBranchCheckRoutingTest extends DashboardIndexRoutingTestCase {

	public function test_repository_branch_check_rejects_missing_and_stale_nonce_without_provider_work(): void {
		$GLOBALS['ran_booster_test_capabilities']['manage_options'] = true;
		$provider  = new DashboardBranchCheckProvider();
		$evidence  = new DashboardBranchCheckEvidenceStore();
		$dashboard = $this->dashboard(
			$this->throwing_secrets(),
			providers: new ProviderRegistry( array( $provider ) ),
			branch_check_evidence: $evidence
		);
		$package   = $this->managed_package( 'example/example.php', 'Example', 'repo-42' );
		$check     = new ReflectionMethod( Dashboard::class, 'requested_package_repository_branch_check' );

		self::assertNull( $check->invoke( $dashboard, $package, 'plugin' ) );

		$_GET = array( 'ran_booster_repository_branch_check' => '1' );
		self::assertNull( $check->invoke( $dashboard, $package, 'plugin' ) );

		$_GET = array(
			'ran_booster_repository_branch_check'  => 'not-a-value',
			'_ran_booster_repository_branch_nonce' => \RAN\wp_create_nonce( \RAN\Admin\PackageAdminController::repository_branch_check_action( $package, 'plugin' ) ),
		);
		self::assertNull( $check->invoke( $dashboard, $package, 'plugin' ) );

		$_GET['_ran_booster_repository_branch_nonce'] = \RAN\wp_create_nonce(
			'ran-booster-repository-branch-check|plugin|different/example.php|branch|1'
		);
		self::assertNull( $check->invoke( $dashboard, $package, 'plugin' ) );

		$GLOBALS['ran_booster_test_capabilities']['manage_options'] = false;
		$_GET['_ran_booster_repository_branch_nonce']               = \RAN\wp_create_nonce(
			\RAN\Admin\PackageAdminController::repository_branch_check_action( $package, 'plugin' )
		);
		self::assertNull( $check->invoke( $dashboard, $package, 'plugin' ) );
		self::assertSame( 0, $provider->prepare_calls );
		self::assertSame( array(), $evidence->database->records, 'Only an explicit, nonce-checked check writes a record; a save or reinstall carries no check request.' );
	}

	public function test_a_check_that_never_starts_stores_nothing_and_keeps_the_earlier_result(): void {
		$GLOBALS['ran_booster_test_capabilities']['manage_options'] = true;
		$provider  = new DashboardBranchCheckProvider();
		$evidence  = new DashboardBranchCheckEvidenceStore();
		$lock      = new DashboardBranchCheckUpdaterLock();
		$dashboard = $this->dashboard( $this->throwing_secrets(), providers: new ProviderRegistry( array( $provider ) ), branch_check_evidence: $evidence, branch_check_lock: $lock );
		$package   = $this->managed_package( 'example/example.php', 'Example', 'repo-42' );
		$check     = new ReflectionMethod( Dashboard::class, 'requested_package_repository_branch_check' );
		$_GET      = array(
			'ran_booster_repository_branch_check'  => '1',
			'_ran_booster_repository_branch_nonce' => \RAN\wp_create_nonce( \RAN\Admin\PackageAdminController::repository_branch_check_action( $package, 'plugin' ) ),
		);
		self::assertSame( 'verified', $check->invoke( $dashboard, $package, 'plugin' ) );
		$records = $evidence->database->records;

		$lock->acquire_fails                         = true;
		$_GET['ran_booster_repository_branch_check'] = '2';
		self::assertSame( 'unable_to_check', $check->invoke( $dashboard, $package, 'plugin' ) );
		self::assertSame( $records, $evidence->database->records );
		self::assertSame( 'verified', $evidence->find( 'plugin', $package, null )['outcome'] ?? null );
	}

	public function test_repository_branch_check_uses_exact_saved_target_and_cleans_prepared_authority(): void {
		$GLOBALS['ran_booster_test_capabilities']['manage_options'] = true;
		$provider  = new DashboardBranchCheckProvider();
		$dashboard = $this->dashboard(
			$this->throwing_secrets(),
			providers: new ProviderRegistry( array( $provider ) )
		);
		$package   = $this->managed_package(
			'example/example.php',
			'Example',
			'repo-42',
			repository: 'owner/example',
			branch: 'feature/test'
		);
		$check     = new ReflectionMethod( Dashboard::class, 'requested_package_repository_branch_check' );
		$_GET      = array(
			'ran_booster_repository_branch_check'  => '1',
			'_ran_booster_repository_branch_nonce' => \RAN\wp_create_nonce(
				\RAN\Admin\PackageAdminController::repository_branch_check_action( $package, 'plugin' )
			),
		);

		self::assertSame( 'verified', $check->invoke( $dashboard, $package, 'plugin' ) );
		self::assertSame( 1, $provider->prepare_calls );
		self::assertSame( 1, $provider->resolved_ref_calls );
		self::assertSame( 1, $provider->cleanup_calls );
		self::assertSame( 'owner/example', $provider->request?->repository->locator );
		self::assertSame( 'repo-42', $provider->request->repository->provider_repository_id );
		self::assertSame( 'feature/test', $provider->request->ref );
		self::assertNull( $provider->request->expected_branch );
		self::assertFalse( $provider->request->repository->private );
		self::assertNull( $provider->request->repository->credential_id );
	}

	public function test_repository_branch_check_consumes_its_one_time_marker_before_repeating_remote_work(): void {
		$GLOBALS['ran_booster_test_capabilities']['manage_options'] = true;
		$provider  = new DashboardBranchCheckProvider();
		$dashboard = $this->dashboard(
			$this->throwing_secrets(),
			providers: new ProviderRegistry( array( $provider ) ),
			branch_check_evidence: new DashboardBranchCheckEvidenceStore()
		);
		$package   = $this->managed_package( 'example/example.php', 'Example', 'repo-42' );
		$check     = new ReflectionMethod( Dashboard::class, 'requested_package_repository_branch_check' );
		$_GET      = array(
			'ran_booster_repository_branch_check'  => '1',
			'_ran_booster_repository_branch_nonce' => \RAN\wp_create_nonce( \RAN\Admin\PackageAdminController::repository_branch_check_action( $package, 'plugin' ) ),
		);

		self::assertSame( 'verified', $check->invoke( $dashboard, $package, 'plugin' ) );
		self::assertThat( $check->invoke( $dashboard, $package, 'plugin' ), self::identicalTo( 'verified' ) );
		self::assertSame( 1, $provider->prepare_calls );

		// Check branch carries a fresh one-time value, so the same package and nonce ask the provider again.
		$args = \RAN\Admin\PackageAdminController::repository_branch_check_args( $package, 'plugin' );
		self::assertSame( \RAN\wp_create_nonce( \RAN\Admin\PackageAdminController::repository_branch_check_action( $package, 'plugin' ) ), $args['_ran_booster_repository_branch_nonce'] );
		$_GET = $args;
		self::assertSame( 'verified', $check->invoke( $dashboard, $package, 'plugin' ) );
		self::assertThat( $check->invoke( $dashboard, $package, 'plugin' ), self::identicalTo( 'verified' ) );
		self::assertSame( 2, $provider->prepare_calls, 'A reload of the same check reuses its result.' );
	}

	public function test_repository_branch_check_holds_the_shared_updater_lock_during_provider_access(): void {
		$GLOBALS['ran_booster_test_capabilities']['manage_options'] = true;
		$provider                     = new DashboardBranchCheckProvider();
		$lock                         = new DashboardBranchCheckUpdaterLock();
		$dashboard                    = $this->dashboard(
			$this->throwing_secrets(),
			providers: new ProviderRegistry( array( $provider ) ),
			branch_check_lock: $lock
		);
		$provider->on_provider_access = static fn () => $lock->record_provider_access();
		$package                      = $this->managed_package( 'example/example.php', 'Example', 'repo-42' );
		$check                        = new ReflectionMethod( Dashboard::class, 'requested_package_repository_branch_check' );
		$_GET                         = array(
			'ran_booster_repository_branch_check'  => '1',
			'_ran_booster_repository_branch_nonce' => \RAN\wp_create_nonce( \RAN\Admin\PackageAdminController::repository_branch_check_action( $package, 'plugin' ) ),
		);

		self::assertSame( 'verified', $check->invoke( $dashboard, $package, 'plugin' ) );
		self::assertSame( array( 'acquire', 'release:branch-check-lock' ), $lock->events );
		self::assertTrue( $lock->was_held_during( 'provider_access' ) );
	}

	public function test_branch_history_completes_only_after_cleanup_and_lock_release(): void {
		foreach ( array( 'success', 'cleanup', 'release' ) as $failure ) {
			$GLOBALS['ran_booster_dashboard_test_user_meta']            = array();
			$GLOBALS['ran_booster_dashboard_test_transients']           = array();
			$GLOBALS['ran_booster_test_capabilities']['manage_options'] = true;
			$provider                     = new DashboardBranchCheckProvider( cleanup_fails: 'cleanup' === $failure );
			$evidence                     = new DashboardBranchCheckEvidenceStore();
			$lock                         = new DashboardBranchCheckUpdaterLock();
			$lock->release_fails          = 'release' === $failure;
			$provider->on_provider_access = static function () use ( $evidence ): void {
				self::assertSame( 'incomplete', $evidence->database->records[1]['status'] );
			};
			$dashboard                    = $this->dashboard( $this->throwing_secrets(), providers: new ProviderRegistry( array( $provider ) ), branch_check_evidence: $evidence, branch_check_lock: $lock );
			$package                      = $this->managed_package( 'example/example.php', 'Example', 'repo-42', repository: 'owner/example', branch: 'main' );
			$check                        = new ReflectionMethod( Dashboard::class, 'requested_package_repository_branch_check' );
			$_GET                         = array(
				'ran_booster_repository_branch_check'  => '1',
				'_ran_booster_repository_branch_nonce' => \RAN\wp_create_nonce( \RAN\Admin\PackageAdminController::repository_branch_check_action( $package, 'plugin' ) ),
			);
			self::assertSame( 'success' === $failure ? 'verified' : 'unable_to_check', $check->invoke( $dashboard, $package, 'plugin' ) );
			self::assertSame( 1, $provider->cleanup_calls );
			self::assertSame( array( 'acquire', 'release:branch-check-lock' ), $lock->events );
			self::assertSame( 'success' === $failure ? 'succeeded' : 'failed', $evidence->database->records[1]['status'] );
			self::assertInstanceOf( \RAN\Activity\ActivityProgress::class, $provider->request?->progress );
			self::assertNotInstanceOf( \RAN\Activity\ActivityOperation::class, $provider->request->progress );
		}
	}

	public function test_repository_branch_check_does_not_reuse_verified_marker_after_its_exact_evidence_is_cleared(): void {
		$GLOBALS['ran_booster_test_capabilities']['manage_options'] = true;
		$provider  = new DashboardBranchCheckProvider();
		$evidence  = new DashboardBranchCheckEvidenceStore();
		$dashboard = $this->dashboard(
			$this->throwing_secrets(),
			providers: new ProviderRegistry( array( $provider ) ),
			branch_check_evidence: $evidence
		);
		$package   = $this->managed_package( 'example/example.php', 'Example', 'repo-42' );
		$check     = new ReflectionMethod( Dashboard::class, 'requested_package_repository_branch_check' );
		$_GET      = array(
			'ran_booster_repository_branch_check'  => '1',
			'_ran_booster_repository_branch_nonce' => \RAN\wp_create_nonce( \RAN\Admin\PackageAdminController::repository_branch_check_action( $package, 'plugin' ) ),
		);

		self::assertSame( 'verified', $check->invoke( $dashboard, $package, 'plugin' ) );
		$evidence->clear( 'plugin', $package );
		self::assertSame( 'verified', $check->invoke( $dashboard, $package, 'plugin' ) );
		self::assertSame( 2, $provider->prepare_calls );
	}

	public function test_repository_branch_check_maps_advisory_evidence_write_failure_without_crashing_settings(): void {
		$GLOBALS['ran_booster_test_capabilities']['manage_options'] = true;
		$provider  = new DashboardBranchCheckProvider();
		$dashboard = $this->dashboard(
			$this->throwing_secrets(),
			providers: new ProviderRegistry( array( $provider ) ),
			branch_check_evidence: new ThrowingDashboardBranchCheckEvidenceStore()
		);
		$package   = $this->managed_package( 'example/example.php', 'Example', 'repo-42' );
		$check     = new ReflectionMethod( Dashboard::class, 'requested_package_repository_branch_check' );
		$_GET      = array(
			'ran_booster_repository_branch_check'  => '1',
			'_ran_booster_repository_branch_nonce' => \RAN\wp_create_nonce( \RAN\Admin\PackageAdminController::repository_branch_check_action( $package, 'plugin' ) ),
		);

		self::assertSame( 'unable_to_check', $check->invoke( $dashboard, $package, 'plugin' ) );
		self::assertSame( 0, $provider->prepare_calls );
	}

	public function test_repository_branch_check_does_not_reuse_its_marker_after_credential_or_default_access_generation_changes(): void {
		$GLOBALS['ran_booster_test_capabilities']['manage_options'] = true;
		$provider         = new DashboardBranchCheckProvider();
		$lookup           = new InMemoryPublicRepositoryLookupProfileStore();
		$lookup->profiles = array( 'gh' => 'public-profile' );
		$evidence         = new DashboardBranchCheckEvidenceStore();
		$dashboard        = $this->dashboard(
			$this->throwing_secrets(),
			providers: new ProviderRegistry( array( $provider ) ),
			public_lookup_profiles: $lookup,
			branch_check_evidence: $evidence
		);
		$package          = $this->managed_package( 'example/example.php', 'Example', 'repo-42' );
		$check            = new ReflectionMethod( Dashboard::class, 'requested_package_repository_branch_check' );
		$_GET             = array(
			'ran_booster_repository_branch_check'  => '1',
			'_ran_booster_repository_branch_nonce' => \RAN\wp_create_nonce( \RAN\Admin\PackageAdminController::repository_branch_check_action( $package, 'plugin' ) ),
		);

		self::assertSame( 'verified', $check->invoke( $dashboard, $package, 'plugin' ) );
		$evidence->bump_profile_generation( 'gh', 'public-profile' );
		self::assertThat( $check->invoke( $dashboard, $package, 'plugin' ), self::identicalTo( 'verified' ) );
		$evidence->bump_provider_generation( 'gh' );
		self::assertThat( $check->invoke( $dashboard, $package, 'plugin' ), self::identicalTo( 'verified' ) );
		self::assertSame( 3, $provider->prepare_calls );
	}

	public function test_repository_branch_check_is_captured_as_sanitized_operational_evidence(): void {
		$GLOBALS['ran_booster_test_capabilities']['manage_options'] = true;
		$directory = sys_get_temp_dir() . '/ran-booster-branch-check-' . bin2hex( random_bytes( 6 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Test-only private fixture directory.
		self::assertTrue( mkdir( $directory, 0700 ) );
		$capture = new TemporaryDebugCapture( $directory . '/secrets.json' );
		$capture->start();
		BoosterLogger::configure_capture( $capture );
		try {
			$provider  = new DashboardBranchCheckProvider();
			$dashboard = $this->dashboard( $this->throwing_secrets(), providers: new ProviderRegistry( array( $provider ) ) );
			$package   = $this->managed_package( 'example/example.php', 'Example', 'repo-42' );
			$_GET      = array(
				'ran_booster_repository_branch_check'  => '1',
				'_ran_booster_repository_branch_nonce' => \RAN\wp_create_nonce( \RAN\Admin\PackageAdminController::repository_branch_check_action( $package, 'plugin' ) ),
			);
			( new ReflectionMethod( Dashboard::class, 'requested_package_repository_branch_check' ) )->invoke( $dashboard, $package, 'plugin' );
			$line = $capture->snapshot()['entries'][0]['line'];
			self::assertStringContainsString( 'repository branch check completed', $line );
			self::assertStringContainsString( '"event":"repository_branch_checked"', $line );
			self::assertStringNotContainsString( 'owner/repository', $line );
		} finally {
			BoosterLogger::configure_capture( null );
			foreach ( array( $directory . '/ran-booster-debug.php', $directory . '/ran-booster-debug.php.lock' ) as $path ) {
				if ( is_file( $path ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test-only fixture cleanup.
					unlink( $path );
				}
			}
			if ( is_dir( $directory ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Test-only fixture cleanup.
				rmdir( $directory );
			}
		}
	}

	public function test_repository_branch_check_uses_package_credential_before_provider_default_public_lookup_profile(): void {
		$GLOBALS['ran_booster_test_capabilities']['manage_options'] = true;
		$provider         = new DashboardBranchCheckProvider();
		$lookup           = new InMemoryPublicRepositoryLookupProfileStore();
		$lookup->profiles = array( 'gh' => 'public-profile' );
		$dashboard        = $this->dashboard(
			$this->throwing_secrets(),
			providers: new ProviderRegistry( array( $provider ) ),
			public_lookup_profiles: $lookup
		);
		$check            = new ReflectionMethod( Dashboard::class, 'requested_package_repository_branch_check' );
		foreach ( array(
			'deployment-profile' => 'deployment-profile',
			''                   => 'public-profile',
		) as $package_credential => $expected ) {
			$package = $this->managed_package( 'example/example.php', 'Example', 'repo-42', credential_id: $package_credential );
			$_GET    = array(
				'ran_booster_repository_branch_check'  => '1',
				'_ran_booster_repository_branch_nonce' => \RAN\wp_create_nonce(
					\RAN\Admin\PackageAdminController::repository_branch_check_action( $package, 'plugin' )
				),
			);

			self::assertSame( 'verified', $check->invoke( $dashboard, $package, 'plugin' ) );
			self::assertSame( 'owner/repository', $provider->request?->repository->locator );
			self::assertSame( 'repo-42', $provider->request->repository->provider_repository_id );
			self::assertFalse( $provider->request->repository->private );
			self::assertSame( $expected, $provider->request->repository->credential_id );
		}
	}

	public function test_repository_branch_check_replaces_earlier_evidence_when_the_provider_is_unavailable(): void {
		$GLOBALS['ran_booster_test_capabilities']['manage_options'] = true;
		$evidence = new DashboardBranchCheckEvidenceStore();
		$package  = $this->managed_package( 'provider-missing/example.php', 'Example', 'repo-42' );
		$evidence->begin_check( 'plugin', $package, null );
		$evidence->record( 'plugin', $package, null, 'verified' );
		$dashboard = $this->dashboard(
			$this->throwing_secrets(),
			providers: new ProviderRegistry(),
			branch_check_evidence: $evidence
		);
		$_GET      = array(
			'ran_booster_repository_branch_check'  => '1',
			'_ran_booster_repository_branch_nonce' => \RAN\wp_create_nonce(
				\RAN\Admin\PackageAdminController::repository_branch_check_action( $package, 'plugin' )
			),
		);

		$outcome = ( new ReflectionMethod( Dashboard::class, 'requested_package_repository_branch_check' ) )->invoke( $dashboard, $package, 'plugin' );

		self::assertSame( 'provider_unavailable', $outcome );
		self::assertSame( 'provider_unavailable', $evidence->find( 'plugin', $package, null )['outcome'] ?? null );
	}

	public function test_repository_branch_check_drops_astored_public_profile_without_the_declared_capability(): void {
		$GLOBALS['ran_booster_test_capabilities']['manage_options'] = true;
		$provider         = new DashboardUncredentialedBranchCheckProvider();
		$lookup           = new InMemoryPublicRepositoryLookupProfileStore();
		$lookup->profiles = array( 'gh' => 'public-profile' );
		$dashboard        = $this->dashboard(
			$this->throwing_secrets(),
			providers: new ProviderRegistry( array( $provider ) ),
			public_lookup_profiles: $lookup
		);
		$package          = $this->managed_package( 'no-capability/example.php', 'Example', 'repo-42' );
		$_GET             = array(
			'ran_booster_repository_branch_check'  => '1',
			'_ran_booster_repository_branch_nonce' => \RAN\wp_create_nonce(
				\RAN\Admin\PackageAdminController::repository_branch_check_action( $package, 'plugin' )
			),
		);

		$outcome = ( new ReflectionMethod( Dashboard::class, 'requested_package_repository_branch_check' ) )->invoke( $dashboard, $package, 'plugin' );

		self::assertSame( 'verified', $outcome );
		self::assertNull( $provider->request?->repository->credential_id );
	}

	public function test_repository_branch_check_does_not_rewrite_private_package_access_as_public_lookup(): void {
		$GLOBALS['ran_booster_test_capabilities']['manage_options'] = true;
		$provider         = new DashboardBranchCheckProvider();
		$lookup           = new InMemoryPublicRepositoryLookupProfileStore();
		$lookup->profiles = array( 'gh' => 'public-profile' );
		$dashboard        = $this->dashboard(
			$this->throwing_secrets(),
			providers: new ProviderRegistry( array( $provider ) ),
			public_lookup_profiles: $lookup
		);
		$package          = $this->managed_package( 'example/example.php', 'Example', 'repo-42', credential_id: 'deployment-profile', is_private: true );
		$check            = new ReflectionMethod( Dashboard::class, 'requested_package_repository_branch_check' );
		$_GET             = array(
			'ran_booster_repository_branch_check'  => '1',
			'_ran_booster_repository_branch_nonce' => \RAN\wp_create_nonce(
				\RAN\Admin\PackageAdminController::repository_branch_check_action( $package, 'plugin' )
			),
		);

		self::assertSame( 'verified', $check->invoke( $dashboard, $package, 'plugin' ) );
		self::assertTrue( $provider->request?->repository->private );
		self::assertSame( 'deployment-profile', $provider->request->repository->credential_id );
	}

	public function test_repository_branch_check_verifies_aconfigured_subdirectory_when_the_provider_supports_it(): void {
		$GLOBALS['ran_booster_test_capabilities']['manage_options'] = true;
		$provider  = new DashboardBranchCheckProvider();
		$dashboard = $this->dashboard( $this->throwing_secrets(), providers: new ProviderRegistry( array( $provider ) ) );
		$package   = $this->managed_package( 'example/example.php', 'Example', 'repo-42', subdirectory: 'packages/example' );
		$_GET      = array(
			'ran_booster_repository_branch_check'  => '1',
			'_ran_booster_repository_branch_nonce' => \RAN\wp_create_nonce( \RAN\Admin\PackageAdminController::repository_branch_check_action( $package, 'plugin' ) ),
		);

		self::assertSame( 'verified', ( new ReflectionMethod( Dashboard::class, 'requested_package_repository_branch_check' ) )->invoke( $dashboard, $package, 'plugin' ) );
		self::assertSame( 1, $provider->path_calls );
		self::assertSame( 'packages/example', $provider->path );
	}

	public function test_repository_branch_check_reports_amissing_configured_subdirectory_precisely(): void {
		$GLOBALS['ran_booster_test_capabilities']['manage_options'] = true;
		$provider  = new DashboardBranchCheckProvider( path_exists: false );
		$dashboard = $this->dashboard( $this->throwing_secrets(), providers: new ProviderRegistry( array( $provider ) ) );
		$package   = $this->managed_package( 'example/example.php', 'Example', 'repo-42', subdirectory: 'packages/missing' );
		$_GET      = array(
			'ran_booster_repository_branch_check'  => '1',
			'_ran_booster_repository_branch_nonce' => \RAN\wp_create_nonce( \RAN\Admin\PackageAdminController::repository_branch_check_action( $package, 'plugin' ) ),
		);

		self::assertSame( 'subdirectory_unavailable', ( new ReflectionMethod( Dashboard::class, 'requested_package_repository_branch_check' ) )->invoke( $dashboard, $package, 'plugin' ) );
		self::assertSame( 1, $provider->path_calls );
		self::assertSame( 1, $provider->cleanup_calls );
	}

	public function test_repository_branch_check_reuses_missing_configured_subdirectory_outcome_without_provider_or_path_work(): void {
		$GLOBALS['ran_booster_test_capabilities']['manage_options'] = true;
		$provider  = new DashboardBranchCheckProvider( path_exists: false );
		$dashboard = $this->dashboard( $this->throwing_secrets(), providers: new ProviderRegistry( array( $provider ) ) );
		$package   = $this->managed_package( 'example/example.php', 'Example', 'repo-42', subdirectory: 'packages/missing' );
		$check     = new ReflectionMethod( Dashboard::class, 'requested_package_repository_branch_check' );
		$_GET      = array(
			'ran_booster_repository_branch_check'  => '1',
			'_ran_booster_repository_branch_nonce' => \RAN\wp_create_nonce( \RAN\Admin\PackageAdminController::repository_branch_check_action( $package, 'plugin' ) ),
		);

		self::assertSame( 'subdirectory_unavailable', $check->invoke( $dashboard, $package, 'plugin' ) );
		self::assertThat( $check->invoke( $dashboard, $package, 'plugin' ), self::identicalTo( 'subdirectory_unavailable' ) );
		self::assertSame( 1, $provider->prepare_calls );
		self::assertSame( 1, $provider->path_calls );
	}

	public function test_repository_branch_check_distinguishes_an_unavailable_path_check_from_amissing_path(): void {
		$GLOBALS['ran_booster_test_capabilities']['manage_options'] = true;
		$provider  = new DashboardBranchCheckProvider( path_check_fails: true );
		$dashboard = $this->dashboard( $this->throwing_secrets(), providers: new ProviderRegistry( array( $provider ) ) );
		$package   = $this->managed_package( 'example/example.php', 'Example', 'repo-42', subdirectory: 'packages/example' );
		$_GET      = array(
			'ran_booster_repository_branch_check'  => '1',
			'_ran_booster_repository_branch_nonce' => \RAN\wp_create_nonce( \RAN\Admin\PackageAdminController::repository_branch_check_action( $package, 'plugin' ) ),
		);

		self::assertSame( 'subdirectory_unverified', ( new ReflectionMethod( Dashboard::class, 'requested_package_repository_branch_check' ) )->invoke( $dashboard, $package, 'plugin' ) );
		self::assertSame( 1, $provider->path_calls );
		self::assertSame( 1, $provider->cleanup_calls );
	}

	public function test_repository_branch_check_reuses_unavailable_configured_subdirectory_outcome_without_provider_or_path_work(): void {
		$GLOBALS['ran_booster_test_capabilities']['manage_options'] = true;
		$provider  = new DashboardBranchCheckProvider( path_check_fails: true );
		$dashboard = $this->dashboard( $this->throwing_secrets(), providers: new ProviderRegistry( array( $provider ) ) );
		$package   = $this->managed_package( 'example/example.php', 'Example', 'repo-42', subdirectory: 'packages/example' );
		$check     = new ReflectionMethod( Dashboard::class, 'requested_package_repository_branch_check' );
		$_GET      = array(
			'ran_booster_repository_branch_check'  => '1',
			'_ran_booster_repository_branch_nonce' => \RAN\wp_create_nonce( \RAN\Admin\PackageAdminController::repository_branch_check_action( $package, 'plugin' ) ),
		);

		self::assertSame( 'subdirectory_unverified', $check->invoke( $dashboard, $package, 'plugin' ) );
		self::assertThat( $check->invoke( $dashboard, $package, 'plugin' ), self::identicalTo( 'subdirectory_unverified' ) );
		self::assertSame( 1, $provider->prepare_calls );
		self::assertSame( 1, $provider->path_calls );
	}

	public function test_repository_branch_check_defers_the_subdirectory_when_the_provider_cannot_inspect_folders(): void {
		$GLOBALS['ran_booster_test_capabilities']['manage_options'] = true;
		$provider  = new DashboardBranchCheckProviderWithoutPathInspector();
		$dashboard = $this->dashboard( $this->throwing_secrets(), providers: new ProviderRegistry( array( $provider ) ) );
		$package   = $this->managed_package( 'example/example.php', 'Example', 'repo-42', subdirectory: 'packages/example' );
		$_GET      = array(
			'ran_booster_repository_branch_check'  => '1',
			'_ran_booster_repository_branch_nonce' => \RAN\wp_create_nonce( \RAN\Admin\PackageAdminController::repository_branch_check_action( $package, 'plugin' ) ),
		);

		self::assertSame( 'subdirectory_deferred', ( new ReflectionMethod( Dashboard::class, 'requested_package_repository_branch_check' ) )->invoke( $dashboard, $package, 'plugin' ) );
		self::assertSame( 0, $provider->path_calls );
	}

	/** @return array<string, array{string, string}> */
	public static function save_check_outcomes(): array {
		return array(
			'missing branch'           => array( 'branch_unavailable', '<a href="{href}">The saved branch could not be found.</a> Check the branch name on the provider.' ),
			'redirected branch'        => array( 'branch_redirected', '<a href="{href}">The repository or branch lookup was redirected.</a> If the branch was renamed, update the branch in package settings; if the repository was renamed or moved, confirm the current name on the provider, stop managing the package (unlink without deleting), and adopt it again under the new repository name.' ),
			'unavailable provider'     => array( 'provider_unavailable', '<a href="{href}">The saved Git provider is unavailable, so Booster could not check the repository and branch.</a>' ),
			'unable to check'          => array( 'unable_to_check', '<a href="{href}">Booster could not access the saved repository and branch.</a> Check the branch name and repository access, then try again.' ),
			'missing subdirectory'     => array( 'subdirectory_unavailable', '<a href="{href}">The saved branch is accessible, but Booster could not find the configured subdirectory.</a> Check the path and try again.' ),
			'unchecked subdirectory'   => array( 'subdirectory_unverified', '<a href="{href}">The saved branch is accessible, but Booster could not check the configured subdirectory.</a> Try again later.' ),
			'passing check'            => array( 'verified', '' ),
			'provider cannot check it' => array( 'subdirectory_deferred', '' ),
		);
	}

	#[DataProvider( 'save_check_outcomes' )]
	public function test_a_save_whose_branch_check_does_not_pass_says_so_beside_the_saved_notice( string $outcome, string $warning ): void {
		$GLOBALS['ran_booster_test_capabilities']['manage_options'] = true;
		$provider = match ( $outcome ) {
			'branch_unavailable' => new DashboardBranchCheckProvider( prepare_failure: 'ref_not_found' ),
			'branch_redirected' => new DashboardBranchCheckProvider( prepare_failure: 'redirect_blocked' ),
			'unable_to_check' => new DashboardBranchCheckProvider( cleanup_fails: true ),
			'subdirectory_unavailable' => new DashboardBranchCheckProvider( path_exists: false ),
			'subdirectory_unverified' => new DashboardBranchCheckProvider( path_check_fails: true ),
			'subdirectory_deferred' => new DashboardBranchCheckProviderWithoutPathInspector(),
			default => new DashboardBranchCheckProvider(),
		};
		$package = $this->managed_package( 'example/example.php', 'Example', 'repo-42', subdirectory: 'packages/example' );
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
		$dashboard = $this->dashboard(
			$this->throwing_secrets(),
			plugins: $plugins,
			providers: new ProviderRegistry( 'provider_unavailable' === $outcome ? array() : array( $provider ) )
		);
		$check     = \RAN\Admin\PackageAdminController::repository_branch_check_args( $package, 'plugin' );
		$saved     = array(
			'package'                   => 'example/example.php',
			'ran_booster_result'        => 'edit',
			'ran_booster_package'       => 'example/example.php',
			'_ran_booster_notice_nonce' => \RAN\wp_create_nonce( 'ran-booster-package-success|plugin|edit|example/example.php' ),
			'return_type'               => 'plugin',
			'return_s'                  => 'needle',
		);

		// The save returns with its result marker, its check and the list it came from.
		$_GET = $saved + $check;
		$data = $dashboard->get_plugins()['data'];

		self::assertSame( $outcome, $data['repository_branch_check_outcome'] );
		if ( '' === $warning ) {
			self::assertCount( 1, $dashboard->messages, 'A passing or deferred check adds nothing to the saved notice.' );
			self::assertSame( 'Plugin was successfully saved.', $dashboard->messages[0]['message'] );
			self::assertSame( 'success', $dashboard->messages[0]['type'] );
			self::assertFalse( $data['package_source']['advanced_open'] );
		} else {
			self::assertCount( 1, $dashboard->messages, 'Qualified save collapses into ONE single amber result (#1379).' );
			$notice = $dashboard->messages[0];
			self::assertSame( 'warning', $notice['type'] );
			self::assertSame( 'ran_booster_package_branch_check', $notice['code'] );
			self::assertSame( 'package_branch_check', $notice['feedback'] );
			self::assertTrue( $notice['summary_only'] ?? false );
			self::assertSame( 'Branch readiness', $notice['action_label'] ?? null );
			self::assertStringStartsWith( 'Plugin saved. ', $notice['message'] );
			self::assertSame( 'Plugin saved. ' . wp_strip_all_tags( str_replace( '{href}', '', $warning ) ), $notice['message'] );
			self::assertTrue( $data['package_source']['advanced_open'], 'Advanced settings open on the card the warning links to.' );

			// The action link reopens this package's card with Advanced settings open, on the save's own check and without its result marker.
			$href = (string) ( $notice['action_url'] ?? '' );
			self::assertSame( 1, preg_match( '/\A(.+\/admin\.php)\?([^#]+)#ran-booster-branch-readiness\z/', $href, $parts ) );
			parse_str( $parts[2] ?? '', $target );
			// WordPress leaves value encoding to the caller; this routing double encodes again, so undo one layer.
			$target = array_map( static fn ( mixed $value ): string => is_string( $value ) ? rawurldecode( $value ) : '', $target );
			self::assertSame(
				array(
					'page'                      => 'ran-booster-plugins',
					'package'                   => 'example/example.php',
					'source_view'               => 'branch',
					'ran_booster_open_advanced' => '1',
				) + $check + array(
					'return_type' => 'plugin',
					'return_s'    => 'needle',
				),
				$target
			);
			self::assertSame( \RAN\wp_create_nonce( \RAN\Admin\PackageAdminController::repository_branch_check_action( $package, 'plugin' ) ), $target['_ran_booster_repository_branch_nonce'], 'The same nonce as the Check branch form on the page.' );

			// Following it shows the same result from the cached check: no provider call, no saved notice, no top warning.
			self::assertInstanceOf( DashboardBranchCheckProvider::class, $provider );
			$calls               = $provider->prepare_calls;
			$dashboard->messages = array();
			$_GET                = $target;
			$data                = $dashboard->get_plugins()['data'];

			self::assertSame( $outcome, $data['repository_branch_check_outcome'] );
			self::assertSame( $calls, $provider->prepare_calls );
			self::assertSame( array(), $dashboard->messages );
			self::assertTrue( $data['package_source']['advanced_open'] );
		}

		// A result marker for another package does not carry this package's check result.
		$dashboard->messages = array();
		$_GET                = array(
			'ran_booster_package'       => 'other/other.php',
			'_ran_booster_notice_nonce' => \RAN\wp_create_nonce( 'ran-booster-package-success|plugin|edit|other/other.php' ),
		) + $saved + $check;
		$dashboard->get_plugins();

		self::assertCount( 1, $dashboard->messages );

		// Check branch runs the same check without the save's result marker, so it adds no notice.
		$dashboard->messages = array();
		$_GET                = array(
			'package'     => 'example/example.php',
			'source_view' => 'branch',
		) + \RAN\Admin\PackageAdminController::repository_branch_check_args( $package, 'plugin' );
		$data                = $dashboard->get_plugins()['data'];

		self::assertSame( $outcome, $data['repository_branch_check_outcome'] );
		self::assertSame( array(), $dashboard->messages );
	}

	public function test_a_save_whose_branch_check_rejects_the_credential_links_credentials_only_with_authority(): void {
		$package = $this->managed_package( 'example/example.php', 'Example', 'repo-42', credential_id: 'cred-77' );
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );

		$run = function ( bool $activate_plugins ) use ( $package, $plugins ): array {
			$GLOBALS['ran_booster_dashboard_test_transients']             = array();
			$GLOBALS['ran_booster_test_capabilities']['manage_options']   = true;
			$GLOBALS['ran_booster_test_capabilities']['update_plugins']   = true;
			$GLOBALS['ran_booster_test_capabilities']['activate_plugins'] = $activate_plugins;
			$provider  = new DashboardBranchCheckProvider( prepare_failure: 'credential_rejected' );
			$registry  = GitHubSupplierState::apply( new ProviderRegistry( array( $provider ) ), ProviderRegistry::GITHUB_BUNDLED );
			$dashboard = $this->dashboard(
				$this->throwing_secrets(),
				plugins: $plugins,
				providers: $registry
			);
			$check     = \RAN\Admin\PackageAdminController::repository_branch_check_args( $package, 'plugin' );
			$_GET      = array(
				'package'                   => 'example/example.php',
				'ran_booster_result'        => 'edit',
				'ran_booster_package'       => 'example/example.php',
				'_ran_booster_notice_nonce' => \RAN\wp_create_nonce( 'ran-booster-package-success|plugin|edit|example/example.php' ),
			) + $check;
			$dashboard->get_plugins();
			self::assertCount( 1, $dashboard->messages );
			return $dashboard->messages[0];
		};

		try {
			$authorized = $run( true );
			self::assertTrue( $authorized['summary_only'] ?? false );
			self::assertSame( 'Plugin saved. The Git provider rejected the selected credential. Replace or update it.', $authorized['message'] );
			self::assertSame(
				'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&view=credentials&replace_credential=cred-77',
				$authorized['action_url'] ?? null
			);
			self::assertSame( 'Check saved credentials', $authorized['action_label'] ?? null );

			$unauthorized = $run( false );
			self::assertTrue( $unauthorized['summary_only'] ?? false );
			self::assertStringContainsString( 'Replace or update it.', (string) $unauthorized['message'] );
			self::assertStringNotContainsString( 'view=credentials', (string) ( $unauthorized['action_url'] ?? '' ) );
			self::assertStringNotContainsString( 'cred-77', (string) ( $unauthorized['action_url'] ?? '' ) );
			self::assertSame( 'Branch readiness', $unauthorized['action_label'] ?? null );
		} finally {
			unset( $GLOBALS['ran_booster_test_capabilities']['activate_plugins'] );
		}
	}

	public function test_post_save_branch_check_links_unavailable_credential_and_survives_non_english_translations(): void {
		$package = $this->managed_package( 'example/example.php', 'Example', 'repo-42', credential_id: 'cred-88' );
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );

		$run = function ( string $prepare_failure, bool $activate_plugins ) use ( $package, $plugins ): array {
			$GLOBALS['ran_booster_dashboard_test_transients']             = array();
			$GLOBALS['ran_booster_test_capabilities']['manage_options']   = true;
			$GLOBALS['ran_booster_test_capabilities']['update_plugins']   = true;
			$GLOBALS['ran_booster_test_capabilities']['activate_plugins'] = $activate_plugins;
			$provider  = new DashboardBranchCheckProvider( prepare_failure: $prepare_failure );
			$registry  = GitHubSupplierState::apply( new ProviderRegistry( array( $provider ) ), ProviderRegistry::GITHUB_BUNDLED );
			$dashboard = $this->dashboard(
				$this->throwing_secrets(),
				plugins: $plugins,
				providers: $registry
			);
			$check     = \RAN\Admin\PackageAdminController::repository_branch_check_args( $package, 'plugin' );
			$_GET      = array(
				'package'                   => 'example/example.php',
				'ran_booster_result'        => 'edit',
				'ran_booster_package'       => 'example/example.php',
				'_ran_booster_notice_nonce' => \RAN\wp_create_nonce( 'ran-booster-package-success|plugin|edit|example/example.php' ),
			) + $check;
			$dashboard->get_plugins();
			self::assertCount( 1, $dashboard->messages );
			return $dashboard->messages[0];
		};

		$previous_translations = $GLOBALS['ran_booster_admin_test_translations'] ?? null;
		try {
			// Single-sentence credential_unavailable (from provider_credential_unavailable) still gets the summary-only action link when authorized.
			$unavailable_authorized = $run( 'credential_store_unavailable', true );
			self::assertTrue( $unavailable_authorized['summary_only'] ?? false );
			self::assertStringContainsString( 'Booster could not read the saved credential.', (string) $unavailable_authorized['message'] );
			self::assertSame(
				'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&view=credentials&replace_credential=cred-88',
				$unavailable_authorized['action_url'] ?? null
			);
			self::assertSame( 'Check saved credentials', $unavailable_authorized['action_label'] ?? null );

			$unavailable_unauthorized = $run( 'credential_store_unavailable', false );
			self::assertTrue( $unavailable_unauthorized['summary_only'] ?? false );
			self::assertStringContainsString( 'Booster could not read the saved credential.', (string) $unavailable_unauthorized['message'] );
			self::assertStringNotContainsString( 'view=credentials', (string) ( $unavailable_unauthorized['action_url'] ?? '' ) );
			self::assertStringNotContainsString( 'cred-88', (string) ( $unavailable_unauthorized['action_url'] ?? '' ) );

			// Non-English translated sentence without the English substring still carries the translated action label cleanly.
			$GLOBALS['ran_booster_admin_test_translations']['ran-booster'] = array(
				'Replace or update it.'   => 'Ersetzen oder aktualisieren Sie die Zugangsdaten.',
				'Check saved credentials' => 'Gespeicherte Zugangsdaten prüfen',
			);
			$translated_authorized = $run( 'credential_rejected', true );
			self::assertTrue( $translated_authorized['summary_only'] ?? false );
			self::assertStringContainsString( 'Ersetzen oder aktualisieren Sie die Zugangsdaten.', (string) $translated_authorized['message'] );
			self::assertSame(
				'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&view=credentials&replace_credential=cred-88',
				$translated_authorized['action_url'] ?? null
			);
			self::assertSame( 'Gespeicherte Zugangsdaten prüfen', $translated_authorized['action_label'] ?? null );
		} finally {
			unset( $GLOBALS['ran_booster_test_capabilities']['activate_plugins'] );
			if ( null === $previous_translations ) {
				unset( $GLOBALS['ran_booster_admin_test_translations'] );
			} else {
				$GLOBALS['ran_booster_admin_test_translations'] = $previous_translations;
			}
		}
	}

	public function test_unverified_save_with_branch_check_warning_emits_strictly_one_warning_notice(): void {
		$GLOBALS['ran_booster_test_capabilities']['manage_options'] = true;
		$GLOBALS['ran_booster_test_capabilities']['update_plugins'] = true;
		$package = $this->managed_package( 'example/example.php', 'Example', 'repo-42' );
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
		$dashboard = $this->dashboard(
			$this->throwing_secrets(),
			plugins: $plugins,
			providers: new ProviderRegistry( array( new DashboardBranchCheckProvider( prepare_failure: 'ref_not_found' ) ) )
		);
		$check     = \RAN\Admin\PackageAdminController::repository_branch_check_args( $package, 'plugin' );
		$_GET      = array(
			'package'                   => 'example/example.php',
			'ran_booster_result'        => 'edit-unverified',
			'ran_booster_package'       => 'example/example.php',
			'_ran_booster_notice_nonce' => \RAN\wp_create_nonce( 'ran-booster-package-success|plugin|edit-unverified|example/example.php' ),
		) + $check;
		$dashboard->get_plugins();

		self::assertCount( 1, $dashboard->messages, 'Unverified save + branch check warning must consolidate into strictly 1 amber warning.' );
		self::assertSame( 'package_branch_check', $dashboard->messages[0]['feedback'] ?? null );
		self::assertTrue( $dashboard->messages[0]['summary_only'] ?? false );
	}

	public function test_anonymous_public_package_not_found_save_and_check_notice_does_not_mention_selected_credential(): void {
		$GLOBALS['ran_booster_test_capabilities']['manage_options'] = true;
		$provider = new DashboardBranchCheckProvider( prepare_failure: 'repository_not_found_or_no_access' );
		$package  = $this->managed_package( 'example/example.php', 'Example', 'repo-42' );
		$plugins  = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
		$dashboard = $this->dashboard(
			$this->throwing_secrets(),
			plugins: $plugins,
			providers: new ProviderRegistry( array( $provider ) )
		);
		$check     = \RAN\Admin\PackageAdminController::repository_branch_check_args( $package, 'plugin' );
		$_GET      = array(
			'package'                   => 'example/example.php',
			'ran_booster_result'        => 'edit',
			'ran_booster_package'       => 'example/example.php',
			'_ran_booster_notice_nonce' => \RAN\wp_create_nonce( 'ran-booster-package-success|plugin|edit|example/example.php' ),
		) + $check;
		$data      = $dashboard->get_plugins()['data'];

		self::assertSame( 'not_found_or_no_access', $data['repository_branch_check_outcome'] );
		self::assertCount( 1, $dashboard->messages );
		$warning_message = (string) ( $dashboard->messages[0]['message'] ?? '' );
		self::assertStringContainsString( 'The repository was not found, or it is private and requires a credential.', $warning_message );
		self::assertStringContainsString( 'Check that the repository exists, or select a credential that can access it.', $warning_message );
		self::assertStringNotContainsString( 'selected credential', $warning_message );
	}

	public function test_reopening_superseded_save_and_check_url_suppresses_stale_branch_check_notice(): void {
		$GLOBALS['ran_booster_test_capabilities']['manage_options'] = true;
		$provider = new DashboardBranchCheckProvider();
		$package  = $this->managed_package( 'example/example.php', 'Example', 'repo-42' );
		$plugins  = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
		$check = \RAN\Admin\PackageAdminController::repository_branch_check_args( $package, 'plugin' );
		$saved = array(
			'package'                   => 'example/example.php',
			'ran_booster_result'        => 'edit',
			'ran_booster_package'       => 'example/example.php',
			'_ran_booster_notice_nonce' => \RAN\wp_create_nonce( 'ran-booster-package-success|plugin|edit|example/example.php' ),
		);

		// Case 1: Reopening the signed save-and-check URL after a newer passing branch check suppresses the stale warning notice.
		$stored_evidence = $this->createStub( \RAN\Deployment\RepositoryBranchCheckEvidenceStore::class );
		$stored_evidence->method( 'profile_fingerprint_for' )->willReturn( 'current-access' );
		$stored_evidence->method( 'find' )->willReturn(
			array(
				'outcome'    => 'verified',
				'checked_at' => '2026-11-21T10:10:00Z',
			)
		);
		$dashboard = $this->dashboard(
			$this->throwing_secrets(),
			plugins: $plugins,
			providers: new ProviderRegistry( array( $provider ) ),
			branch_check_evidence: $stored_evidence
		);
		$action    = \RAN\Admin\PackageAdminController::repository_branch_check_action( $package, 'plugin' );
		$marker    = 'ran_booster_branch_check_' . hash(
			'sha256',
			\RAN\get_current_user_id() . "\0" . $action . "\0" . $check['_ran_booster_repository_branch_nonce'] . "\0" . $check['ran_booster_repository_branch_check'] . "\0current-access"
		);
		$GLOBALS['ran_booster_dashboard_test_transients'][ $marker ] = array(
			'outcome'    => 'credential_rejected',
			'checked_at' => '2026-11-21T10:00:00Z',
		);

		$_GET = $saved + $check;
		$data = $dashboard->get_plugins()['data'];

		self::assertSame( 'credential_rejected', $data['repository_branch_check_outcome'] );
		self::assertTrue( $data['repository_branch_check_replayed'] );
		self::assertSame( '2026-11-21T10:00:00Z', $data['repository_branch_check_replayed_at'] );
		self::assertCount( 1, $dashboard->messages, 'A superseded replayed check must not emit ran_booster_package_branch_check.' );
		self::assertSame( 'success', $dashboard->messages[0]['type'] );
		self::assertFalse( $data['package_source']['advanced_open'] );

		// Case 2: Reopening the signed save-and-check URL after a newer passing update attempt also suppresses the stale warning notice.
		$failed_evidence = $this->createStub( \RAN\Deployment\RepositoryBranchCheckEvidenceStore::class );
		$failed_evidence->method( 'profile_fingerprint_for' )->willReturn( 'current-access' );
		$failed_evidence->method( 'current_generation' )->willReturn( 0 );
		$failed_evidence->method( 'find' )->willReturn(
			array(
				'outcome'    => 'credential_rejected',
				'checked_at' => '2026-11-21T10:00:00Z',
			)
		);
		require_once dirname( __DIR__, 2 ) . '/Deployment/AttemptRepositoryDatabase.php';
		$attempt_db       = new \RAN\Tests\Deployment\AttemptRepositoryDatabase();
		$attempt_req      = new \RAN\Deployment\DeploymentRequest(
			(string) $package->get_repository(),
			null,
			false,
			(string) $package->get_branch(),
			(string) $package->get_slug(),
			null,
			\RAN\Deployment\DeploymentPolicy::MANUAL,
			1,
			50 * 1024 * 1024,
			'example/example.php',
			\RAN\AdoptionIdentity::of( $package )
		);
		$attempt_db->rows = array(
			9 => array(
				'id'                      => 9,
				'correlation_id'          => str_repeat( 'b', 32 ),
				'source'                  => 'manual',
				'operation'               => 'update',
				'package_type'            => 'plugin',
				'package_slug'            => (string) $package->get_slug(),
				'package_source'          => 'branch',
				'package_source_revision' => 1,
				'provider'                => 'gh',
				'provider_repository_id'  => 'repo-42',
				'requested_ref'           => (string) $package->get_branch(),
				'resolved_ref'            => null,
				'delivery_id'             => null,
				'delivery_digest'         => null,
				'state'                   => \RAN\Deployment\DeploymentState::SUCCEEDED->value,
				'mutation_started_at'     => null,
				'outcome_code'            => \RAN\Deployment\DeploymentOutcome::CODE_DEPLOYED,
				'request_json'            => $attempt_req->to_json(),
				'created_at'              => '2026-11-21 10:04:00',
				'finished_at'             => '2026-11-21 10:05:00',
				'resolved_at'             => null,
				'resolved_by'             => null,
			),
		);
		$attempts         = new DeploymentAttemptRepository(
			$attempt_db,
			'wp_ran_booster_deployment_attempts',
			static fn (): \DateTimeImmutable => new \DateTimeImmutable( '2026-11-21 10:05:00', new \DateTimeZone( 'UTC' ) ),
			database_lifecycle: $this->createStub( Database::class )
		);
		$dashboard_update = $this->dashboard(
			$this->throwing_secrets(),
			deployment_attempts: $attempts,
			plugins: $plugins,
			providers: new ProviderRegistry( array( $provider ) ),
			branch_check_evidence: $failed_evidence
		);

		$_GET        = $saved + $check;
		$update_data = $dashboard_update->get_plugins()['data'];

		self::assertCount( 1, $dashboard_update->messages, 'A newer passing update must also suppress the replayed ran_booster_package_branch_check notice.' );
		self::assertSame( 'success', $dashboard_update->messages[0]['type'] );
		self::assertFalse( $update_data['package_source']['advanced_open'] );
	}

	public function test_repository_branch_check_fails_closed_when_cleanup_fails(): void {
		$GLOBALS['ran_booster_test_capabilities']['manage_options'] = true;
		$provider  = new DashboardBranchCheckProvider( cleanup_fails: true );
		$dashboard = $this->dashboard(
			$this->throwing_secrets(),
			providers: new ProviderRegistry( array( $provider ) )
		);
		$package   = $this->managed_package( 'example/example.php', 'Example', 'repo-42' );
		$check     = new ReflectionMethod( Dashboard::class, 'requested_package_repository_branch_check' );
		$_GET      = array(
			'ran_booster_repository_branch_check'  => '1',
			'_ran_booster_repository_branch_nonce' => \RAN\wp_create_nonce(
				\RAN\Admin\PackageAdminController::repository_branch_check_action( $package, 'plugin' )
			),
		);

		self::assertSame( 'unable_to_check', $check->invoke( $dashboard, $package, 'plugin' ) );
		self::assertSame( 1, $provider->prepare_calls );
		self::assertSame( 1, $provider->cleanup_calls );
	}

	public function test_a_release_save_runs_the_post_save_release_check_once_and_warns_on_failure_for_plugins_and_themes(): void {
		$GLOBALS['ran_booster_test_capabilities']['manage_options'] = true;
		$GLOBALS['ran_booster_test_capabilities']['update_plugins'] = true;
		$GLOBALS['ran_booster_test_capabilities']['update_themes']  = true;

		/** @var list<array{0: 'plugin'|'theme', 1: string, 2: string, 3: string, 4: string}> $cases */
		$cases = array(
			array( 'plugin', 'example/example.php', 'release_current', '', '' ),
			array( 'theme', 'example-theme', 'refresh_rejected', 'warning', 'cannot be used' ),
			array( 'plugin', 'example/example.php', 'refresh_check_failed', 'error', 'release check failed' ),
			array( 'plugin', 'example/example.php', 'refresh_skipped_disabled', 'info', 'Check not run.' ),
			array( 'theme', 'example-theme', 'refresh_skipped_forced_off', 'info', 'Check not run.' ),
		);
		foreach ( $cases as [$type, $identifier, $outcome_code, $expected_notice_type, $expected_snippet] ) {
			$GLOBALS['ran_booster_dashboard_test_transients'] = array();
			$package = $this->managed_package(
				$identifier,
				'plugin' === $type ? 'Example' : 'Example Theme',
				'repo-42',
				source: \RAN\PackageSource::RELEASE_ASSET,
				credential_id: 'edited-cred'
			);

			$plugins = $this->createStub( PluginRepository::class );
			$themes  = $this->createStub( ThemeRepository::class );
			if ( 'plugin' === $type ) {
				$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
			} else {
				$themes->method( 'booster_theme_from_stylesheet' )->willReturn( $package );
			}

			$dashboard = $this->dashboard(
				$this->throwing_secrets(),
				plugins: $plugins,
				themes: $themes
			);
			$check     = \RAN\Admin\PackageAdminController::release_check_args( $package, $type );
			$saved     = array(
				'package'                   => $identifier,
				'ran_booster_result'        => 'edit',
				'ran_booster_package'       => $identifier,
				'_ran_booster_notice_nonce' => \RAN\wp_create_nonce( 'ran-booster-package-success|' . $type . '|edit|' . $identifier ),
			);

			$concurrent_checks = new \ArrayObject();
			$release_controls  = null;
			$tracking          = new class( $concurrent_checks, $outcome_code, $plugins, $themes, $saved, $check, $release_controls, fn ( PluginRepository $p, ThemeRepository $t, ?ReleaseManagementControls $rm ): \RAN\Tests\Admin\RoutingDashboard => $this->dashboard( $this->throwing_secrets(), plugins: $p, themes: $t, release_management: $rm ) ) extends NativeReleaseTrackingFacade {
				/** @var list<array{0: string, 1: string, 2: int}> */
				public array $calls = array();
				/** @var array{id:int,status:string,reason:string,checked_at:int}|null */
				public ?array $check_row = null;
				private ?ReleaseManagementControls $controls_ref;
				/** @var \Closure(PluginRepository, ThemeRepository, ?ReleaseManagementControls): \RAN\Tests\Admin\RoutingDashboard */
				private \Closure $make_dashboard;

				/**
				 * @param \ArrayObject<int, bool> $concurrent_checks
				 * @param array<string, string> $saved
				 * @param array<string, string> $check
				 * @param \Closure(PluginRepository, ThemeRepository, ?ReleaseManagementControls): \RAN\Tests\Admin\RoutingDashboard $make_dashboard
				 */
				public function __construct(
					private readonly \ArrayObject $concurrent_checks,
					private readonly string $outcome_code,
					private readonly PluginRepository $plugins,
					private readonly ThemeRepository $themes,
					private readonly array $saved,
					private readonly array $check,
					?ReleaseManagementControls &$controls,
					\Closure $make_dashboard
				) {
					$this->controls_ref   = &$controls;
					$this->make_dashboard = $make_dashboard;
				}

				public function status( string $type, string $identifier ): ReleaseTrackingStatus {
					return new ReleaseTrackingStatus(
						$type,
						$identifier,
						\RAN\PackageSource::RELEASE_ASSET->value,
						1,
						'repo-42',
						'manual',
						new ReleaseTrackingEligibility( ReleaseTrackingEligibility::ELIGIBLE ),
						installed_version: '1.0.0',
						latest_version: '1.0.0'
					);
				}

				public function refresh_after_save( string $type, string $identifier, int $expected_source_revision ): ReleaseTrackingResult {
					$this->calls[] = array( $type, $identifier, $expected_source_revision );
					if ( 0 === $this->concurrent_checks->count() ) {
						// A concurrent request arriving before the first writes its completion marker must not re-run the provider.
						$this->concurrent_checks->append( true );
						$concurrent = ( $this->make_dashboard )( $this->plugins, $this->themes, $this->controls_ref );
						$_GET       = $this->saved + $this->check;
						'plugin' === $type ? $concurrent->get_plugins() : $concurrent->get_themes();
					}
					if ( 'release_current' === $this->outcome_code ) {
						$this->check_row = array(
							'id'         => 1,
							'status'     => 'succeeded',
							'reason'     => 'no_newer_candidate',
							'checked_at' => 1700000000,
						);
						return ReleaseTrackingResult::succeeded( 'release_current', 'Current.' );
					}
					return ReleaseTrackingResult::failed( $this->outcome_code, 'Failed.' );
				}
			};
			$release_controls  = new ReleaseManagementControls(
				$tracking,
				$this->createStub( NativeProspectiveReleaseFacade::class ),
				static fn (): \RAN\AddOn\ReleaseTracking\ProspectiveReleaseResult => \RAN\AddOn\ReleaseTracking\ProspectiveReleaseResult::failure( 'unavailable' ),
				last_check: static fn (): ?array => $tracking->check_row
			);
			$dashboard         = $this->dashboard(
				$this->throwing_secrets(),
				plugins: $plugins,
				themes: $themes,
				release_management: $release_controls
			);

			$_GET = $saved + $check;
			$data = 'plugin' === $type ? $dashboard->get_plugins()['data'] : $dashboard->get_themes()['data'];

			self::assertSame( 1, $concurrent_checks->count() );
			self::assertSame( array( array( $type, $identifier, 1 ) ), $tracking->calls, 'Concurrent loads must not run the post-save release refresh twice.' );
			if ( '' === $expected_notice_type ) {
				self::assertCount( 1, $dashboard->messages );
				self::assertFalse( $data['package_source']['advanced_open'] );
			} else {
				self::assertCount( 1, $dashboard->messages, 'Qualified release save collapses into ONE single result (#1379).' );
				$notice = $dashboard->messages[0];
				self::assertSame( $expected_notice_type, $notice['type'] );
				self::assertSame( 'ran_booster_package_release_check', $notice['code'] );
				self::assertSame( 'package_release_check', $notice['feedback'] );
				$release_notice_check = \RAN\Admin\Feedback\FeedbackFlash::check_result( $outcome_code );
				$subject              = 'theme' === $type ? 'Theme' : 'Plugin';
				if ( in_array( $expected_notice_type, array( 'warning', 'info' ), true ) ) {
					self::assertTrue( $notice['summary_only'] ?? false );
					self::assertArrayNotHasKey( 'title', $notice );
					self::assertStringStartsWith( $subject . ' saved. ', (string) $notice['message'] );
					self::assertStringContainsString( $expected_snippet, (string) $notice['message'] );
					if ( 'refresh_rejected' === $outcome_code ) {
						self::assertStringContainsString( 'panel=activity&activity_package=', (string) ( $notice['action_url'] ?? '' ) );
						self::assertSame( 'View Activity', $notice['action_label'] ?? null );
					} else {
						self::assertStringContainsString( '#ran-booster-advanced-source-settings', (string) ( $notice['action_url'] ?? '' ) );
						self::assertSame( 'Release readiness', $notice['action_label'] ?? null );
					}
					ob_start();
					$messages = array( $notice );
					require dirname( __DIR__, 3 ) . '/views/notices.php';
					$rendered_notice = (string) ob_get_clean();
					self::assertStringContainsString( 'data-feedback-key="package_release_check"', $rendered_notice );
					self::assertStringContainsString( 'data-intent="' . $expected_notice_type . '"', $rendered_notice );
					self::assertStringNotContainsString( 'data-ran-booster-ui-notice', $rendered_notice );
				} elseif ( is_array( $release_notice_check ) && '' !== $release_notice_check[2] ) {
					$expected_detail_html = \RAN\Admin\Feedback\FeedbackFlash::check_result_detail_html(
						$outcome_code,
						(string) ( $package->get_provider_code() ?? '' ),
						$type,
						$identifier
					);
					self::assertIsString( $notice['title'] ?? null );
					self::assertStringContainsString( '#ran-booster-advanced-source-settings', (string) $notice['title'] );
					self::assertStringContainsString( $expected_snippet, (string) $notice['title'] . ' ' . (string) $notice['message'] );
					self::assertSame( $expected_detail_html, $notice['message'] );
					if ( 'refresh_check_failed' === $outcome_code ) {
						self::assertStringContainsString( 'panel=activity&amp;activity_package=', $notice['message'] );
						self::assertStringContainsString( '>Activity</a>', $notice['message'] );
					}

					ob_start();
					$messages = array( $notice );
					require dirname( __DIR__, 3 ) . '/views/notices.php';
					$rendered_notice = (string) ob_get_clean();
					self::assertMatchesRegularExpression(
						'/<div[^>]*class="notice notice-' . preg_quote( $expected_notice_type, '/' ) . ' inline ran-wp-ui-notice ran-wp-ui-box-sizing is-' . preg_quote( $expected_notice_type, '/' ) . '"[^>]*>\s*<div class="ran-wp-ui-text is-heading-md ran-wp-ui-notice__title"><a href="[^"]*#ran-booster-advanced-source-settings">' . preg_quote( $subject . ' saved. ' . $release_notice_check[1], '/' ) . '<\/a><\/div>\s*<div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content><p>' . preg_quote( $expected_detail_html, '/' ) . '<\/p>\s*<\/div>/',
						$rendered_notice
					);
				} else {
					self::assertArrayNotHasKey( 'title', $notice );
					self::assertStringContainsString( $expected_snippet, (string) $notice['message'] );
					self::assertStringContainsString( '#ran-booster-advanced-source-settings', (string) ( $notice['action_url'] ?? $notice['message'] ) );
				}
				self::assertTrue( $data['package_source']['advanced_open'] );
			}

			// Reloading the exact same URL reuses the stored completion marker without re-running the refresh.
			$dashboard->messages = array();
			$_GET                = array( 'package' => $identifier ) + $check;
			'plugin' === $type ? $dashboard->get_plugins() : $dashboard->get_themes();
			self::assertCount( 1, $tracking->calls, 'Reloading the same check token must not re-run the release refresh.' );

			// After the completion marker expires, the same valid URL and nonce still cannot re-run the refresh because the pending ticket was claimed.
			$GLOBALS['ran_booster_dashboard_test_transients'] = array();
			$dashboard->messages                              = array();
			$_GET = $saved + $check;
			'plugin' === $type ? $dashboard->get_plugins() : $dashboard->get_themes();
			self::assertCount( 1, $tracking->calls, 'An expired completion marker must not allow the consumed token to re-run the release refresh.' );

			// A mutated token or a forged nonce without an issued pending ticket cannot trigger a refresh either.
			$forged_token        = '0000000000000000' === $check['ran_booster_release_save_check']
				? '1111111111111111'
				: '0000000000000000';
			$dashboard->messages = array();
			$_GET                = $saved + array(
				'ran_booster_release_save_check'  => $forged_token,
				'_ran_booster_release_save_nonce' => $check['_ran_booster_release_save_nonce'],
			);
			'plugin' === $type ? $dashboard->get_plugins() : $dashboard->get_themes();
			$_GET = $saved + array(
				'ran_booster_release_save_check'  => $forged_token,
				'_ran_booster_release_save_nonce' => \RAN\wp_create_nonce(
					\RAN\Admin\PackageAdminController::release_check_action( $package, $type, $forged_token )
				),
			);
			'plugin' === $type ? $dashboard->get_plugins() : $dashboard->get_themes();
			self::assertCount( 1, $tracking->calls, 'Mutated or unissued tokens must never run the release refresh.' );
		}
	}

	public function test_a_failed_release_save_ticket_write_reports_that_the_release_check_could_not_start(): void {
		$GLOBALS['ran_booster_test_capabilities']['manage_options'] = true;
		$GLOBALS['ran_booster_test_capabilities']['update_plugins'] = true;
		$GLOBALS['ran_booster_test_capabilities']['update_themes']  = true;

		/** @var list<array{0: 'plugin'|'theme', 1: string}> $cases */
		$cases = array(
			array( 'plugin', 'example/example.php' ),
			array( 'theme', 'example-theme' ),
		);
		foreach ( $cases as [$type, $identifier] ) {
			$GLOBALS['ran_booster_dashboard_test_transients'] = array();
			$package = $this->managed_package(
				$identifier,
				'plugin' === $type ? 'Example' : 'Example Theme',
				'repo-42',
				source: \RAN\PackageSource::RELEASE_ASSET,
				credential_id: 'edited-cred'
			);
			$plugins = $this->createStub( PluginRepository::class );
			$themes  = $this->createStub( ThemeRepository::class );
			if ( 'plugin' === $type ) {
				$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
			} else {
				$themes->method( 'booster_theme_from_stylesheet' )->willReturn( $package );
			}

			$calls            = new \ArrayObject();
			$release_controls = new ReleaseManagementControls(
				new class( $calls ) extends NativeReleaseTrackingFacade {
					/** @param \ArrayObject<int, bool> $calls */
					public function __construct( private readonly \ArrayObject $calls ) {}

					public function status( string $type, string $identifier ): ReleaseTrackingStatus {
						return new ReleaseTrackingStatus(
							$type,
							$identifier,
							\RAN\PackageSource::RELEASE_ASSET->value,
							1,
							'repo-42',
							'manual',
							new ReleaseTrackingEligibility( ReleaseTrackingEligibility::ELIGIBLE )
						);
					}

					public function refresh_after_save( string $type, string $identifier, int $expected_source_revision ): ReleaseTrackingResult {
						unset( $type, $identifier, $expected_source_revision );
						$this->calls->append( true );
						return ReleaseTrackingResult::succeeded( 'release_current', 'Current.' );
					}
				},
				$this->createStub( NativeProspectiveReleaseFacade::class ),
				static fn (): \RAN\AddOn\ReleaseTracking\ProspectiveReleaseResult => \RAN\AddOn\ReleaseTracking\ProspectiveReleaseResult::failure( 'unavailable' )
			);

			try {
				$GLOBALS['ran_booster_dashboard_test_transient_write_failure'] = true;
				$check = \RAN\Admin\PackageAdminController::release_check_args( $package, $type );
				$GLOBALS['ran_booster_dashboard_test_transient_write_failure'] = false;

				self::assertSame( 'failed', $check['ran_booster_release_save_check'] );
				$saved     = array(
					'package'                   => $identifier,
					'ran_booster_result'        => 'edit',
					'ran_booster_package'       => $identifier,
					'_ran_booster_notice_nonce' => \RAN\wp_create_nonce( 'ran-booster-package-success|' . $type . '|edit|' . $identifier ),
				);
				$dashboard = $this->dashboard(
					$this->throwing_secrets(),
					plugins: $plugins,
					themes: $themes,
					release_management: $release_controls
				);
				$_GET      = $saved + $check;
				$data      = 'plugin' === $type ? $dashboard->get_plugins()['data'] : $dashboard->get_themes()['data'];

				self::assertSame( 0, $calls->count(), 'A failed ticket write must not invoke the provider.' );
				self::assertCount( 1, $dashboard->messages, 'Qualified release save collapses into ONE single result (#1379).' );
				self::assertSame( 'error', $dashboard->messages[0]['type'] );
				self::assertSame( 'ran_booster_package_release_check', $dashboard->messages[0]['code'] );
				self::assertSame( 'package_release_check', $dashboard->messages[0]['feedback'] );
				self::assertArrayNotHasKey( 'title', $dashboard->messages[0] );
				self::assertStringContainsString( 'The release check could not start.', $dashboard->messages[0]['message'] );
				self::assertStringContainsString( '#ran-booster-advanced-source-settings', $dashboard->messages[0]['message'] );
				self::assertTrue( $data['package_source']['advanced_open'] );

				// Unsigned or forged failed sentinel values must be ignored.
				$dashboard->messages = array();
				$_GET                = $saved + array(
					'ran_booster_release_save_check'  => 'failed',
					'_ran_booster_release_save_nonce' => 'forged-nonce',
				);
				$unsigned            = 'plugin' === $type ? $dashboard->get_plugins()['data'] : $dashboard->get_themes()['data'];
				self::assertSame( 0, $calls->count() );
				self::assertCount( 1, $dashboard->messages );
				self::assertFalse( $unsigned['package_source']['advanced_open'] );

				// A valid ticket evicted before the first redirect GET still makes zero provider calls
				// and reports ONE collapsed qualified-save amber warning opening Advanced settings (#1379).
				$evicted_check                                    = \RAN\Admin\PackageAdminController::release_check_args( $package, $type );
				$GLOBALS['ran_booster_dashboard_test_transients'] = array();
				$evicted_dashboard                                = $this->dashboard(
					$this->throwing_secrets(),
					plugins: $plugins,
					themes: $themes,
					release_management: $release_controls
				);
				$_GET    = $saved + $evicted_check;
				$evicted = 'plugin' === $type ? $evicted_dashboard->get_plugins()['data'] : $evicted_dashboard->get_themes()['data'];
				self::assertSame( 0, $calls->count(), 'An evicted ticket must not invoke the provider.' );
				self::assertCount( 1, $evicted_dashboard->messages );
				self::assertSame( 'warning', $evicted_dashboard->messages[0]['type'] );
				self::assertSame( 'ran_booster_package_release_check', $evicted_dashboard->messages[0]['code'] );
				self::assertSame( 'package_release_check', $evicted_dashboard->messages[0]['feedback'] );
				self::assertTrue( $evicted_dashboard->messages[0]['summary_only'] ?? false );
				self::assertArrayNotHasKey( 'title', $evicted_dashboard->messages[0] );
				self::assertStringContainsString( 'Releases were not checked.', $evicted_dashboard->messages[0]['message'] );
				self::assertStringContainsString( '#ran-booster-advanced-source-settings', (string) ( $evicted_dashboard->messages[0]['action_url'] ?? '' ) );
				self::assertTrue( $evicted['package_source']['advanced_open'] );
			} finally {
				$GLOBALS['ran_booster_dashboard_test_transient_write_failure'] = false;
			}
		}
	}
}
