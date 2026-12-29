<?php
/**
 * Dashboard repository branch-check execution, lock/cleanup invariants, caching, credentials, and subdirectory verification tests.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin\DashboardRouting;

use RAN\Activity\{ActivityOperation, ActivityProgress};
use RAN\Admin\PackageAdminController;
use RAN\Dashboard;
use RAN\Deployment\RepositoryBranchCheckEvidenceStore;
use RAN\Logging\{BoosterLogger, TemporaryDebugCapture};
use RAN\Package;
use RAN\RepositoryProvider\{ArchiveRequest, PreparedArchive, ProviderCode, ProviderMetadata, ProviderRegistry, RepositoryProvider};
use RAN\Tests\RepositoryProvider\Support\ExternalFixturePreparedArchive;
use RAN\Tests\Support\{InMemoryPublicRepositoryLookupProfileStore, StubRepositoryProvider, TempDirectoryTrait};
use ReflectionMethod;
use RuntimeException;

final class DashboardBranchCheckRoutingTest extends DashboardIndexRoutingTestCase {
	use TempDirectoryTrait;

	public function test_branch_check_gates_nonce_value_capability_and_lock_without_corrupting_evidence(): void {
		$GLOBALS['ran_booster_test_capabilities']['manage_options'] = true;
		$provider  = new DashboardBranchCheckProvider();
		$evidence  = new DashboardBranchCheckEvidenceStore();
		$lock      = new DashboardBranchCheckUpdaterLock();
		$dashboard = $this->dashboard( $this->throwing_secrets(), providers: new ProviderRegistry( array( $provider ) ), branch_check_evidence: $evidence, branch_check_lock: $lock );
		$package   = $this->managed_package( 'example/example.php', 'Example', 'repo-42' );
		$action    = PackageAdminController::repository_branch_check_action( $package, 'plugin' );

		self::assertNull( $this->invoke_check( $dashboard, $package ) );
		$_GET = array( 'ran_booster_repository_branch_check' => '1' );
		self::assertNull( $this->invoke_check( $dashboard, $package ) );
		$_GET = array_combine( array( 'ran_booster_repository_branch_check', '_ran_booster_repository_branch_nonce' ), array( 'not-a-value', \RAN\wp_create_nonce( $action ) ) );
		self::assertNull( $this->invoke_check( $dashboard, $package ) );
		$_GET = array_combine( array( 'ran_booster_repository_branch_check', '_ran_booster_repository_branch_nonce' ), array( '1', \RAN\wp_create_nonce( 'ran-booster-repository-branch-check|plugin|different/example.php|branch|1' ) ) );
		self::assertNull( $this->invoke_check( $dashboard, $package ) );

		$GLOBALS['ran_booster_test_capabilities']['manage_options'] = false;
		$_GET = array_combine( array( 'ran_booster_repository_branch_check', '_ran_booster_repository_branch_nonce' ), array( '1', \RAN\wp_create_nonce( $action ) ) );
		self::assertNull( $this->invoke_check( $dashboard, $package ) );
		self::assertSame( 0, $provider->prepare_calls );
		self::assertSame( array(), $evidence->database->records );

		// Valid check succeeds and holds lock; a subsequent check that fails to acquire lock stores nothing and keeps earlier verified evidence.
		$GLOBALS['ran_booster_test_capabilities']['manage_options'] = true;
		$provider->on_provider_access                               = static fn () => $lock->record_provider_access();
		self::assertSame( 'verified', $this->invoke_check( $dashboard, $package ) );
		self::assertSame( array( 'acquire', 'release:branch-check-lock' ), $lock->events );
		self::assertTrue( $lock->was_held_during( 'provider_access' ) );
		$records = $evidence->database->records;

		$lock->acquire_fails                         = true;
		$_GET['ran_booster_repository_branch_check'] = '2';
		self::assertSame( 'unable_to_check', $this->invoke_check( $dashboard, $package ) );
		self::assertSame( $records, $evidence->database->records );
		self::assertSame( 'verified', $evidence->find( 'plugin', $package, null )['outcome'] ?? null );
	}

	public function test_branch_check_uses_exact_target_completes_after_cleanup_and_lock_and_redacts_debug_log(): void {
		$GLOBALS['ran_booster_test_capabilities']['manage_options'] = true;
		$provider  = new DashboardBranchCheckProvider();
		$dashboard = $this->dashboard( $this->throwing_secrets(), providers: new ProviderRegistry( array( $provider ) ) );
		$package   = $this->managed_package( 'example/example.php', 'Example', 'repo-42', repository: 'owner/example', branch: 'feature/test' );
		$_GET      = $this->valid_check_query( $package );

		self::assertSame( 'verified', $this->invoke_check( $dashboard, $package ) );
		self::assertSame( array( 1, 1, 1 ), array( $provider->prepare_calls, $provider->resolved_ref_calls, $provider->cleanup_calls ) );
		self::assertSame( 'owner/example', $provider->request?->repository->locator );
		self::assertSame( 'repo-42', $provider->request->repository->provider_repository_id );
		self::assertSame( 'feature/test', $provider->request->ref );
		self::assertNull( $provider->request->expected_branch );
		self::assertFalse( $provider->request->repository->private );
		self::assertNull( $provider->request->repository->credential_id );

		foreach ( array( 'success', 'cleanup', 'release' ) as $mode ) {
			$GLOBALS['ran_booster_dashboard_test_user_meta']  = array();
			$GLOBALS['ran_booster_dashboard_test_transients'] = array();
			$p                     = new DashboardBranchCheckProvider( cleanup_fails: 'cleanup' === $mode );
			$evidence              = new DashboardBranchCheckEvidenceStore();
			$lock                  = new DashboardBranchCheckUpdaterLock();
			$lock->release_fails   = 'release' === $mode;
			$p->on_provider_access = static function () use ( $evidence ): void {
				self::assertSame( 'incomplete', $evidence->database->records[1]['status'] );
			};
			$dash                  = $this->dashboard( $this->throwing_secrets(), providers: new ProviderRegistry( array( $p ) ), branch_check_evidence: $evidence, branch_check_lock: $lock );
			$_GET                  = $this->valid_check_query( $package );
			self::assertSame( 'success' === $mode ? 'verified' : 'unable_to_check', $this->invoke_check( $dash, $package ), $mode );
			self::assertSame( 1, $p->cleanup_calls );
			self::assertSame( array( 'acquire', 'release:branch-check-lock' ), $lock->events );
			self::assertSame( 'success' === $mode ? 'succeeded' : 'failed', $evidence->database->records[1]['status'] );
			self::assertInstanceOf( ActivityProgress::class, $p->request?->progress );
			self::assertNotInstanceOf( ActivityOperation::class, $p->request->progress );
		}

		// Sanitized operational debug capture omits repository locator.
		$directory = $this->make_temp_dir( 'ran-booster-branch-check-' );
		$capture   = new TemporaryDebugCapture( $directory . '/secrets.json' );
		$capture->start();
		BoosterLogger::configure_capture( $capture );
		try {
			$GLOBALS['ran_booster_dashboard_test_transients'] = array();
			$log_pkg = $this->managed_package( 'example/example.php', 'Example', 'repo-42' );
			$_GET    = $this->valid_check_query( $log_pkg );
			$this->invoke_check( $this->dashboard( $this->throwing_secrets(), providers: new ProviderRegistry( array( new DashboardBranchCheckProvider() ) ) ), $log_pkg );
			$line = $capture->snapshot()['entries'][0]['line'];
			self::assertStringContainsString( '"event":"repository_branch_checked"', $line );
			self::assertStringNotContainsString( 'owner/repository', $line );
		} finally {
			BoosterLogger::configure_capture( null );
		}
	}

	public function test_branch_check_marker_reuse_invalidation_and_evidence_write_failure(): void {
		$GLOBALS['ran_booster_test_capabilities']['manage_options'] = true;
		$provider         = new DashboardBranchCheckProvider();
		$lookup           = new InMemoryPublicRepositoryLookupProfileStore();
		$lookup->profiles = array( 'gh' => 'public-profile' );
		$evidence         = new DashboardBranchCheckEvidenceStore();
		$dashboard        = $this->dashboard( $this->throwing_secrets(), providers: new ProviderRegistry( array( $provider ) ), public_lookup_profiles: $lookup, branch_check_evidence: $evidence );
		$package          = $this->managed_package( 'example/example.php', 'Example', 'repo-42' );

		$_GET = $this->valid_check_query( $package );
		self::assertSame( array( 'verified', 'verified' ), array( $this->invoke_check( $dashboard, $package ), $this->invoke_check( $dashboard, $package ) ) );
		self::assertSame( 1, $provider->prepare_calls );

		// Fresh one-time value reruns once and then caches on reload.
		$args = PackageAdminController::repository_branch_check_args( $package, 'plugin' );
		self::assertSame( \RAN\wp_create_nonce( PackageAdminController::repository_branch_check_action( $package, 'plugin' ) ), $args['_ran_booster_repository_branch_nonce'] );
		$_GET = $args;
		self::assertSame( array( 'verified', 'verified' ), array( $this->invoke_check( $dashboard, $package ), $this->invoke_check( $dashboard, $package ) ) );
		self::assertSame( 2, $provider->prepare_calls );

		// Clearing evidence or bumping profile/provider generation invalidates marker reuse.
		$evidence->clear( 'plugin', $package );
		$after_clear = $this->invoke_check( $dashboard, $package );
		$evidence->bump_profile_generation( 'gh', 'public-profile' );
		$after_profile = $this->invoke_check( $dashboard, $package );
		$evidence->bump_provider_generation( 'gh' );
		$after_provider = $this->invoke_check( $dashboard, $package );
		self::assertSame( array( 'verified', 'verified', 'verified' ), array( $after_clear, $after_profile, $after_provider ) );
		self::assertSame( 5, $provider->prepare_calls );

		// Advisory evidence write failure fails closed before provider work.
		$throw_provider = new DashboardBranchCheckProvider();
		$throw_evidence = $this->createStub( RepositoryBranchCheckEvidenceStore::class );
		$throw_evidence->method( 'begin_check' )->willThrowException( new RuntimeException( 'evidence unavailable' ) );
		$throw_evidence->method( 'record' )->willThrowException( new RuntimeException( 'evidence unavailable' ) );
		$throw_dash = $this->dashboard( $this->throwing_secrets(), providers: new ProviderRegistry( array( $throw_provider ) ), branch_check_evidence: $throw_evidence );
		$_GET       = $this->valid_check_query( $package );
		self::assertSame( 'unable_to_check', $this->invoke_check( $throw_dash, $package ) );
		self::assertSame( 0, $throw_provider->prepare_calls );
	}

	public function test_branch_check_credential_selection_provider_availability_and_subdirectory_outcomes(): void {
		$GLOBALS['ran_booster_test_capabilities']['manage_options'] = true;
		$lookup           = new InMemoryPublicRepositoryLookupProfileStore();
		$lookup->profiles = array( 'gh' => 'public-profile' );

		// Package credential overrides provider default public lookup; private never rewrites as public lookup; uncredentialed provider drops public profile.
		$provider  = new DashboardBranchCheckProvider();
		$dashboard = $this->dashboard( $this->throwing_secrets(), providers: new ProviderRegistry( array( $provider ) ), public_lookup_profiles: $lookup );
		foreach ( array(
			array( 'deployment-profile', false, 'deployment-profile' ),
			array( '', false, 'public-profile' ),
			array( 'deployment-profile', true, 'deployment-profile' ),
		) as $i => list( $cred, $private, $expected_cred ) ) {
			$pkg  = $this->managed_package( 'example/example.php', 'Example', 'repo-42', credential_id: $cred, is_private: $private );
			$_GET = $this->valid_check_query( $pkg, (string) ( $i + 1 ) );
			self::assertSame( 'verified', $this->invoke_check( $dashboard, $pkg ) );
			self::assertSame( $private, $provider->request?->repository->private );
			self::assertSame( $expected_cred, $provider->request->repository->credential_id );
		}

		$uncred_request = null;
		$uncred         = new StubRepositoryProvider(
			new ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub', 'https://example.test/', 'Owner' ),
			prepare_archive: static function ( ArchiveRequest $request ) use ( &$uncred_request ): PreparedArchive {
				$uncred_request = $request;

				return new ExternalFixturePreparedArchive( 'https://example.test/archive.zip', str_repeat( 'a', 40 ) );
			}
		);
		$pkg_nc         = $this->managed_package( 'no-cap/example.php', 'Example', 'repo-42' );
		$_GET           = $this->valid_check_query( $pkg_nc );
		self::assertSame( 'verified', $this->invoke_check( $this->dashboard( $this->throwing_secrets(), providers: new ProviderRegistry( array( $uncred ) ), public_lookup_profiles: $lookup ), $pkg_nc ) );
		self::assertNull( $uncred_request?->repository->credential_id );

		// Unavailable provider overwrites earlier verified evidence.
		$evidence = new DashboardBranchCheckEvidenceStore();
		$pkg_miss = $this->managed_package( 'provider-missing/example.php', 'Example', 'repo-42' );
		$evidence->begin_check( 'plugin', $pkg_miss, null );
		$evidence->record( 'plugin', $pkg_miss, null, 'verified' );
		$_GET = $this->valid_check_query( $pkg_miss );
		self::assertSame( 'provider_unavailable', $this->invoke_check( $this->dashboard( $this->throwing_secrets(), providers: new ProviderRegistry(), branch_check_evidence: $evidence ), $pkg_miss ) );
		self::assertSame( 'provider_unavailable', $evidence->find( 'plugin', $pkg_miss, null )['outcome'] ?? null );

		// Subdirectory inspection: exists, missing (cached), path check fails (cached), and deferred without inspector.
		/** @var list<array{RepositoryProvider, string, string, int, bool}> $sub_cases */
		$sub_cases = array(
			array( new DashboardBranchCheckProvider(), 'packages/example', 'verified', 1, false ),
			array( new DashboardBranchCheckProvider( path_exists: false ), 'packages/missing', 'subdirectory_unavailable', 1, true ),
			array( new DashboardBranchCheckProvider( path_check_fails: true ), 'packages/example', 'subdirectory_unverified', 1, true ),
			array( $this->provider_without_path_inspector(), 'packages/example', 'subdirectory_deferred', 0, false ),
		);
		foreach ( $sub_cases as $i => list( $sub_provider, $subdir, $expected_outcome, $expected_path_calls, $recheck_cache ) ) {
			$GLOBALS['ran_booster_dashboard_test_transients'] = array();
			$sub_pkg       = $this->managed_package( 'sub-' . $i . '/example.php', 'Example', 'repo-42', subdirectory: $subdir );
			$sub_dash      = $this->dashboard( $this->throwing_secrets(), providers: new ProviderRegistry( array( $sub_provider ) ) );
			$_GET          = $this->valid_check_query( $sub_pkg );
			$first_outcome = $this->invoke_check( $sub_dash, $sub_pkg );
			self::assertSame( $expected_outcome, $first_outcome, $expected_outcome );
			if ( $sub_provider instanceof DashboardBranchCheckProvider ) {
				self::assertSame( $expected_path_calls, $sub_provider->path_calls, $expected_outcome );
			}
			if ( $recheck_cache ) {
				$cached_outcome = $this->invoke_check( $sub_dash, $sub_pkg );
				self::assertSame( $expected_outcome, $cached_outcome );
				self::assertInstanceOf( DashboardBranchCheckProvider::class, $sub_provider );
				self::assertSame( 1, $sub_provider->prepare_calls );
				self::assertSame( 1, $sub_provider->path_calls );
			}
		}
	}

	private function invoke_check( Dashboard $dashboard, Package $package ): ?string {
		$result = ( new ReflectionMethod( Dashboard::class, 'requested_package_repository_branch_check' ) )->invoke( $dashboard, $package, 'plugin' );
		return is_string( $result ) ? $result : null;
	}

	/** @return array<string, string> */
	private function valid_check_query( Package $package, string $token = '1' ): array {
		return array_combine(
			array( 'ran_booster_repository_branch_check', '_ran_booster_repository_branch_nonce' ),
			array( $token, \RAN\wp_create_nonce( PackageAdminController::repository_branch_check_action( $package, 'plugin' ) ) )
		);
	}
}
