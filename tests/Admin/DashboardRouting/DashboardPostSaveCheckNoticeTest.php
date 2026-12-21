<?php
/**
 * Dashboard post-save branch check notice consolidation, capability link gating, and replay-suppression tests.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin\DashboardRouting;

use PHPUnit\Framework\Attributes\DataProvider;
use RAN\Admin\PackageAdminController;
use RAN\Deployment\{DeploymentAttemptRepository, DeploymentOutcome, DeploymentPolicy, DeploymentRequest, DeploymentState, RepositoryBranchCheckEvidenceStore};
use RAN\{AdoptionIdentity, Package};
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\Storage\{Database, PluginRepository};
use RAN\Tests\Admin\Support\GitHubSupplierState;
use RAN\Tests\Deployment\AttemptRepositoryDatabase;

final class DashboardPostSaveCheckNoticeTest extends DashboardIndexRoutingTestCase {

	/** @return array<string, array{string, string}> */
	public static function save_check_outcomes(): array {
		return array(
			'missing branch'         => array( 'branch_unavailable', '<a href="{href}">The saved branch could not be found.</a> Check the branch name on the provider.' ),
			'redirected branch'      => array( 'branch_redirected', '<a href="{href}">The repository or branch lookup was redirected.</a> If the branch was renamed, update the branch in package settings; if the repository was renamed or moved, confirm the current name on the provider, stop managing the package without deleting it, and connect it again under the new repository name.' ),
			'unavailable provider'   => array( 'provider_unavailable', '<a href="{href}">The saved Git provider is unavailable, so Booster could not check the repository and branch.</a>' ),
			'unable to check'        => array( 'unable_to_check', '<a href="{href}">Booster could not access the saved repository and branch.</a> Check the branch name and repository access, then try again.' ),
			'missing subdirectory'   => array( 'subdirectory_unavailable', '<a href="{href}">The saved branch is accessible, but Booster could not find the configured subdirectory.</a> Check the path and try again.' ),
			'unchecked subdirectory' => array( 'subdirectory_unverified', '<a href="{href}">The saved branch is accessible, but Booster could not check the configured subdirectory.</a> Try again later.' ),
			'passing check'          => array( 'verified', '' ),
			'deferred subdirectory'  => array( 'subdirectory_deferred', '' ),
		);
	}

	#[DataProvider( 'save_check_outcomes' )]
	public function test_save_branch_check_consolidates_notice_caches_reopen_and_ignores_unrelated_markers( string $outcome, string $warning ): void {
		$GLOBALS['ran_booster_test_capabilities']['manage_options'] = true;
		$provider = match ( $outcome ) {
			'branch_unavailable'       => new DashboardBranchCheckProvider( prepare_failure: 'ref_not_found' ),
			'branch_redirected'        => new DashboardBranchCheckProvider( prepare_failure: 'redirect_blocked' ),
			'unable_to_check'          => new DashboardBranchCheckProvider( cleanup_fails: true ),
			'subdirectory_unavailable' => new DashboardBranchCheckProvider( path_exists: false ),
			'subdirectory_unverified'  => new DashboardBranchCheckProvider( path_check_fails: true ),
			'subdirectory_deferred'    => new DashboardBranchCheckProviderWithoutPathInspector(),
			default                    => new DashboardBranchCheckProvider(),
		};
		$package = $this->managed_package( 'example/example.php', 'Example', 'repo-42', subdirectory: 'packages/example' );
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
		$dashboard = $this->dashboard( $this->throwing_secrets(), plugins: $plugins, providers: new ProviderRegistry( 'provider_unavailable' === $outcome ? array() : array( $provider ) ) );
		$check     = PackageAdminController::repository_branch_check_args( $package, 'plugin' );
		$saved     = array_combine( array( 'package', 'ran_booster_result', 'ran_booster_package', '_ran_booster_notice_nonce', 'return_type', 'return_s' ), array( 'example/example.php', 'edit', 'example/example.php', \RAN\wp_create_nonce( 'ran-booster-package-success|plugin|edit|example/example.php' ), 'plugin', 'needle' ) );

		$_GET = array_replace( $saved, $check );
		$data = $dashboard->get_plugins()['data'];
		self::assertSame( $outcome, $data['repository_branch_check_outcome'] );
		self::assertCount( 1, $dashboard->messages );
		if ( '' === $warning ) {
			self::assertSame( 'success', $dashboard->messages[0]['type'] );
			self::assertFalse( $data['package_source']['advanced_open'] );
		} else {
			$notice = $dashboard->messages[0];
			self::assertSame( array( 'warning', 'ran_booster_package_branch_check', 'package_branch_check', true, 'Branch readiness' ), array( $notice['type'], $notice['code'], $notice['feedback'], $notice['summary_only'] ?? false, $notice['action_label'] ?? null ) );
			self::assertSame( 'Plugin saved. ' . wp_strip_all_tags( str_replace( '{href}', '', $warning ) ), $notice['message'] );
			self::assertTrue( $data['package_source']['advanced_open'] );

			self::assertSame( 1, preg_match( '/\A(.+\/admin\.php)\?([^#]+)#ran-booster-branch-readiness\z/', (string) ( $notice['action_url'] ?? '' ), $parts ) );
			parse_str( $parts[2] ?? '', $target );
			$target = array_map( static fn ( mixed $value ): string => is_string( $value ) ? rawurldecode( $value ) : '', $target );
			self::assertSame( array_replace( array_combine( array( 'page', 'package', 'source_view', 'ran_booster_open_advanced' ), array( 'ran-booster-plugins', 'example/example.php', 'branch', '1' ) ), $check, array_combine( array( 'return_type', 'return_s' ), array( 'plugin', 'needle' ) ) ), $target );
			self::assertInstanceOf( DashboardBranchCheckProvider::class, $provider );
			$calls               = $provider->prepare_calls;
			$dashboard->messages = array();
			$_GET                = $target;
			$reopen              = $dashboard->get_plugins()['data'];
			self::assertSame( $outcome, $reopen['repository_branch_check_outcome'] );
			self::assertSame( $calls, $provider->prepare_calls );
			self::assertSame( array(), $dashboard->messages );
			self::assertTrue( $reopen['package_source']['advanced_open'] );
		}

		// Result marker for another package does not attach this check; standalone check emits no save notice.
		$dashboard->messages = array();
		$_GET                = array_replace( $saved, $check, array_combine( array( 'ran_booster_package', '_ran_booster_notice_nonce' ), array( 'other/other.php', \RAN\wp_create_nonce( 'ran-booster-package-success|plugin|edit|other/other.php' ) ) ) );
		$dashboard->get_plugins();
		self::assertCount( 1, $dashboard->messages );

		$dashboard->messages = array();
		$_GET                = array_replace( array_combine( array( 'package', 'source_view' ), array( 'example/example.php', 'branch' ) ), PackageAdminController::repository_branch_check_args( $package, 'plugin' ) );
		self::assertSame( $outcome, $dashboard->get_plugins()['data']['repository_branch_check_outcome'] );
		self::assertSame( array(), $dashboard->messages );
	}

	public function test_credential_rejected_unavailable_translations_unverified_and_anonymous_notices(): void {
		$package = $this->managed_package( 'example/example.php', 'Example', 'repo-42', credential_id: 'cred-77' );
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );

		$run = function ( string $failure, bool $activate, Package $pkg, string $result = 'edit' ): array {
			$GLOBALS['ran_booster_dashboard_test_transients'] = array();
			$GLOBALS['ran_booster_test_capabilities']         = array_combine( array( 'manage_options', 'update_plugins', 'activate_plugins' ), array( true, true, $activate ) );
			$stub = $this->createStub( PluginRepository::class );
			$stub->method( 'booster_plugin_from_file' )->willReturn( $pkg );
			$registry  = GitHubSupplierState::apply( new ProviderRegistry( array( new DashboardBranchCheckProvider( prepare_failure: $failure ) ) ), ProviderRegistry::GITHUB_BUNDLED );
			$dashboard = $this->dashboard( $this->throwing_secrets(), plugins: $stub, providers: $registry );
			$_GET      = array_replace( array_combine( array( 'package', 'ran_booster_result', 'ran_booster_package', '_ran_booster_notice_nonce' ), array( 'example/example.php', $result, 'example/example.php', \RAN\wp_create_nonce( 'ran-booster-package-success|plugin|' . $result . '|example/example.php' ) ) ), PackageAdminController::repository_branch_check_args( $pkg, 'plugin' ) );
			$data      = $dashboard->get_plugins()['data'];
			self::assertCount( 1, $dashboard->messages );
			return array( $dashboard->messages[0], $data );
		};

		$prev_trans = $GLOBALS['ran_booster_admin_test_translations'] ?? null;
		try {
			foreach ( array( 'credential_rejected', 'credential_store_unavailable' ) as $failure ) {
				list( $auth ) = $run( $failure, true, $package );
				self::assertSame( 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&view=credentials&replace_credential=cred-77', $auth['action_url'] ?? null, $failure );
				self::assertSame( 'Check saved credentials', $auth['action_label'] ?? null );

				list( $unauth ) = $run( $failure, false, $package );
				self::assertStringNotContainsString( 'view=credentials', (string) ( $unauth['action_url'] ?? '' ) );
				self::assertStringNotContainsString( 'cred-77', (string) ( $unauth['action_url'] ?? '' ) );
				self::assertSame( 'Branch readiness', $unauth['action_label'] ?? null );
			}

			$GLOBALS['ran_booster_admin_test_translations']['ran-booster'] = array_combine( array( 'Replace or update it.', 'Check saved credentials' ), array( 'Ersetzen oder aktualisieren Sie die Zugangsdaten.', 'Gespeicherte Zugangsdaten prüfen' ) );
			list( $translated ) = $run( 'credential_rejected', true, $package );
			self::assertStringContainsString( 'Ersetzen oder aktualisieren Sie die Zugangsdaten.', (string) $translated['message'] );
			self::assertSame( 'Gespeicherte Zugangsdaten prüfen', $translated['action_label'] ?? null );

			list( $unverified ) = $run( 'ref_not_found', true, $package, 'edit-unverified' );
			self::assertSame( 'package_branch_check', $unverified['feedback'] ?? null );
			self::assertTrue( $unverified['summary_only'] ?? false );

			$public_pkg                   = $this->managed_package( 'example/example.php', 'Example', 'repo-42' );
			list( $anon_msg, $anon_data ) = $run( 'repository_not_found_or_no_access', false, $public_pkg );
			self::assertSame( 'not_found_or_no_access', $anon_data['repository_branch_check_outcome'] );
			self::assertStringContainsString( 'The repository was not found, or it is private and requires a credential.', (string) $anon_msg['message'] );
			self::assertStringNotContainsString( 'selected credential', (string) $anon_msg['message'] );
		} finally {
			if ( null === $prev_trans ) {
				unset( $GLOBALS['ran_booster_admin_test_translations'] );
			} else {
				$GLOBALS['ran_booster_admin_test_translations'] = $prev_trans;
			}
		}
	}

	public function test_superseded_replayed_save_and_check_url_suppresses_stale_warning(): void {
		$GLOBALS['ran_booster_test_capabilities']['manage_options'] = true;
		$package = $this->managed_package( 'example/example.php', 'Example', 'repo-42' );
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
		$check  = PackageAdminController::repository_branch_check_args( $package, 'plugin' );
		$saved  = array_combine( array( 'package', 'ran_booster_result', 'ran_booster_package', '_ran_booster_notice_nonce' ), array( 'example/example.php', 'edit', 'example/example.php', \RAN\wp_create_nonce( 'ran-booster-package-success|plugin|edit|example/example.php' ) ) );
		$action = PackageAdminController::repository_branch_check_action( $package, 'plugin' );
		$marker = 'ran_booster_branch_check_' . hash( 'sha256', \RAN\get_current_user_id() . "\0" . $action . "\0" . $check['_ran_booster_repository_branch_nonce'] . "\0" . $check['ran_booster_repository_branch_check'] . "\0current-access" );
		$GLOBALS['ran_booster_dashboard_test_transients'][ $marker ] = array_combine( array( 'outcome', 'checked_at' ), array( 'credential_rejected', '2026-11-21T10:00:00Z' ) );

		// Case 1: newer passing branch check suppresses replayed stale warning.
		$newer_check = $this->createStub( RepositoryBranchCheckEvidenceStore::class );
		$newer_check->method( 'profile_fingerprint_for' )->willReturn( 'current-access' );
		$newer_check->method( 'find' )->willReturn( array_combine( array( 'outcome', 'checked_at' ), array( 'verified', '2026-11-21T10:10:00Z' ) ) );
		$dash1 = $this->dashboard( $this->throwing_secrets(), plugins: $plugins, providers: new ProviderRegistry( array( new DashboardBranchCheckProvider() ) ), branch_check_evidence: $newer_check );
		$_GET  = array_replace( $saved, $check );
		$data1 = $dash1->get_plugins()['data'];
		self::assertTrue( $data1['repository_branch_check_replayed'] );
		self::assertSame( '2026-11-21T10:00:00Z', $data1['repository_branch_check_replayed_at'] );
		self::assertSame( 'success', $dash1->messages[0]['type'] );
		self::assertFalse( $data1['package_source']['advanced_open'] );

		// Case 2: newer passing update attempt suppresses replayed stale warning.
		$failed_ev = $this->createStub( RepositoryBranchCheckEvidenceStore::class );
		$failed_ev->method( 'profile_fingerprint_for' )->willReturn( 'current-access' );
		$failed_ev->method( 'current_generation' )->willReturn( 0 );
		$failed_ev->method( 'find' )->willReturn( array_combine( array( 'outcome', 'checked_at' ), array( 'credential_rejected', '2026-11-21T10:00:00Z' ) ) );
		$attempt_db       = new AttemptRepositoryDatabase();
		$attempt_req      = new DeploymentRequest( (string) $package->get_repository(), null, false, (string) $package->get_branch(), (string) $package->get_slug(), null, DeploymentPolicy::MANUAL, 1, 50 * 1024 * 1024, 'example/example.php', AdoptionIdentity::of( $package ) );
		$attempt_db->rows = array(
			9 => array_combine(
				array( 'id', 'correlation_id', 'source', 'operation', 'package_type', 'package_slug', 'package_source', 'package_source_revision', 'provider', 'provider_repository_id', 'requested_ref', 'resolved_ref', 'delivery_id', 'delivery_digest', 'state', 'mutation_started_at', 'outcome_code', 'request_json', 'created_at', 'finished_at', 'resolved_at', 'resolved_by' ),
				array( 9, str_repeat( 'b', 32 ), 'manual', 'update', 'plugin', (string) $package->get_slug(), 'branch', 1, 'gh', 'repo-42', (string) $package->get_branch(), null, null, null, DeploymentState::SUCCEEDED->value, null, DeploymentOutcome::CODE_DEPLOYED, $attempt_req->to_json(), '2026-11-21 10:04:00', '2026-11-21 10:05:00', null, null )
			),
		);
		$attempts         = new DeploymentAttemptRepository( $attempt_db, 'wp_ran_booster_deployment_attempts', static fn (): \DateTimeImmutable => new \DateTimeImmutable( '2026-11-21 10:05:00', new \DateTimeZone( 'UTC' ) ), database_lifecycle: $this->createStub( Database::class ) );
		$dash2            = $this->dashboard( $this->throwing_secrets(), deployment_attempts: $attempts, plugins: $plugins, providers: new ProviderRegistry( array( new DashboardBranchCheckProvider() ) ), branch_check_evidence: $failed_ev );
		$_GET             = array_replace( $saved, $check );
		$data2            = $dash2->get_plugins()['data'];
		self::assertCount( 1, $dash2->messages );
		self::assertSame( 'success', $dash2->messages[0]['type'] );
		self::assertFalse( $data2['package_source']['advanced_open'] );
	}
}
