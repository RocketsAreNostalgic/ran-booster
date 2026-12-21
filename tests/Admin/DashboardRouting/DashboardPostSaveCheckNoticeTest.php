<?php
/**
 * Dashboard post-save branch and release check notice consolidation, capability link gating, replay suppression, and ticket tests.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin\DashboardRouting;

use PHPUnit\Framework\Attributes\DataProvider;
use RAN\AddOn\ReleaseTracking\{NativeProspectiveReleaseFacade, NativeReleaseTrackingFacade, ProspectiveReleaseResult, ReleaseTrackingEligibility, ReleaseTrackingResult, ReleaseTrackingStatus};
use RAN\Admin\Feedback\FeedbackFlash;
use RAN\Admin\PackageAdminController;
use RAN\Admin\ReleaseManagement\ReleaseManagementControls;
use RAN\Deployment\{DeploymentAttemptRepository, DeploymentOutcome, DeploymentPolicy, DeploymentRequest, DeploymentState, RepositoryBranchCheckEvidenceStore};
use RAN\{AdoptionIdentity, Package, PackageSource};
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\Storage\{Database, PluginRepository, ThemeRepository};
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

	public function test_post_save_release_check_concurrency_notices_forged_tokens_and_ticket_failures(): void {
		$GLOBALS['ran_booster_test_capabilities'] = array_fill_keys( array( 'manage_options', 'update_plugins', 'update_themes' ), true );
		/** @var list<array{'plugin'|'theme', string, string, string, string}> $cases */
		$cases = array(
			array( 'plugin', 'example/example.php', 'release_current', '', '' ),
			array( 'theme', 'example-theme', 'refresh_rejected', 'warning', 'cannot be used' ),
			array( 'plugin', 'example/example.php', 'refresh_check_failed', 'error', 'release check failed' ),
			array( 'plugin', 'example/example.php', 'refresh_skipped_disabled', 'info', 'Check not run.' ),
			array( 'theme', 'example-theme', 'refresh_skipped_forced_off', 'info', 'Check not run.' ),
		);
		foreach ( $cases as list( $type, $id, $code, $notice_type, $snippet ) ) {
			$GLOBALS['ran_booster_dashboard_test_transients'] = array();
			$pkg     = $this->managed_package( $id, 'Example', 'repo-42', source: PackageSource::RELEASE_ASSET, credential_id: 'edited-cred' );
			$plugins = $this->createStub( PluginRepository::class );
			$themes  = $this->createStub( ThemeRepository::class );
			'plugin' === $type ? $plugins->method( 'booster_plugin_from_file' )->willReturn( $pkg ) : $themes->method( 'booster_theme_from_stylesheet' )->willReturn( $pkg );
			$check = PackageAdminController::release_check_args( $pkg, $type );
			$saved = array_combine( array( 'package', 'ran_booster_result', 'ran_booster_package', '_ran_booster_notice_nonce' ), array( $id, 'edit', $id, \RAN\wp_create_nonce( 'ran-booster-package-success|' . $type . '|edit|' . $id ) ) );
			/** @var \ArrayObject<int, array{0:string,1:string,2:int}> $calls */
			$calls = new \ArrayObject();
			/** @var \ArrayObject<int, bool> $conc */
			$conc  = new \ArrayObject();
			$rm    = null;
			$track = new class( $calls, $conc, $code, $plugins, $themes, $saved, $check, $rm, fn ( PluginRepository $p, ThemeRepository $t, ?ReleaseManagementControls $c ): \RAN\Tests\Admin\RoutingDashboard => $this->dashboard( $this->throwing_secrets(), plugins: $p, themes: $t, release_management: $c ) ) extends NativeReleaseTrackingFacade {
				/** @var array{id:int,status:string,reason:string,checked_at:int}|null */
				public ?array $check_row = null;
				private ?ReleaseManagementControls $controls_ref;
				/**
				 * @param \ArrayObject<int, array{0:string,1:string,2:int}>                                                     $calls
				 * @param \ArrayObject<int, bool>                                                                               $conc
				 * @param array<string, string>                                                                                 $saved
				 * @param array<string, string>                                                                                 $check
				 * @param \Closure(PluginRepository, ThemeRepository, ?ReleaseManagementControls): \RAN\Tests\Admin\RoutingDashboard $make
				 */
				public function __construct( private \ArrayObject $calls, private \ArrayObject $conc, private string $code, private PluginRepository $plugins, private ThemeRepository $themes, private array $saved, private array $check, ?ReleaseManagementControls &$rm, private \Closure $make ) {
					$this->controls_ref = &$rm;
				}
				public function status( string $type, string $identifier ): ReleaseTrackingStatus {
					return new ReleaseTrackingStatus( $type, $identifier, PackageSource::RELEASE_ASSET->value, 1, 'repo-42', 'manual', new ReleaseTrackingEligibility( ReleaseTrackingEligibility::ELIGIBLE ), installed_version: '1.0.0', latest_version: '1.0.0' );
				}
				public function refresh_after_save( string $type, string $identifier, int $expected_source_revision ): ReleaseTrackingResult {
					$this->calls->append( array( $type, $identifier, $expected_source_revision ) );
					if ( 0 === $this->conc->count() ) {
						$this->conc->append( true );
						$_GET = array_replace( $this->saved, $this->check );
						$c    = ( $this->make )( $this->plugins, $this->themes, $this->controls_ref );
						'plugin' === $type ? $c->get_plugins() : $c->get_themes();
					}
					if ( 'release_current' === $this->code ) {
						$this->check_row = array_combine( array( 'id', 'status', 'reason', 'checked_at' ), array( 1, 'succeeded', 'no_newer_candidate', 1700000000 ) );
						return ReleaseTrackingResult::succeeded( 'release_current', 'Current.' );
					}
					return ReleaseTrackingResult::failed( $this->code, 'Failed.' );
				}
			};
			$rm    = new ReleaseManagementControls( $track, $this->createStub( NativeProspectiveReleaseFacade::class ), static fn (): ProspectiveReleaseResult => ProspectiveReleaseResult::failure( 'unavailable' ), last_check: static fn (): ?array => $track->check_row );
			$dash  = $this->dashboard( $this->throwing_secrets(), plugins: $plugins, themes: $themes, release_management: $rm );
			$_GET  = array_replace( $saved, $check );
			$data  = 'plugin' === $type ? $dash->get_plugins()['data'] : $dash->get_themes()['data'];
			self::assertSame( 1, $conc->count() );
			self::assertSame( array( array( $type, $id, 1 ) ), $calls->getArrayCopy() );
			self::assertCount( 1, $dash->messages );
			if ( '' === $notice_type ) {
				self::assertFalse( $data['package_source']['advanced_open'] );
			} else {
				$n = $dash->messages[0];
				self::assertSame( array( $notice_type, 'ran_booster_package_release_check', 'package_release_check', true ), array( $n['type'], $n['code'], $n['feedback'], $data['package_source']['advanced_open'] ) );
				$messages = array( $n );
				ob_start();
				require dirname( __DIR__, 3 ) . '/views/notices.php';
				$rendered = (string) ob_get_clean();
				if ( 'error' === $notice_type ) {
					self::assertSame( FeedbackFlash::check_result_detail_html( $code, 'gh', $type, $id ), $n['message'] );
					self::assertStringContainsString( 'notice-error', $rendered );
				} else {
					self::assertTrue( $n['summary_only'] ?? false );
					self::assertStringContainsString( $snippet, (string) $n['message'] );
					self::assertStringContainsString( 'data-intent="' . $notice_type . '"', $rendered );
					self::assertStringNotContainsString( 'data-ran-booster-ui-notice', $rendered );
				}
			}

			// Reload, expired completion marker, and mutated/forged tokens never re-run refresh.
			$_GET = array_replace( array( 'package' => $id ), $check );
			'plugin' === $type ? $dash->get_plugins() : $dash->get_themes();
			$GLOBALS['ran_booster_dashboard_test_transients'] = array();
			$_GET = array_replace( $saved, $check );
			'plugin' === $type ? $dash->get_plugins() : $dash->get_themes();
			$forged = '0000000000000000' === $check['ran_booster_release_save_check'] ? '1111111111111111' : '0000000000000000';
			foreach ( array( $check['_ran_booster_release_save_nonce'], \RAN\wp_create_nonce( PackageAdminController::release_check_action( $pkg, $type, $forged ) ) ) as $nonce ) {
				$_GET = array_replace( $saved, array_combine( array( 'ran_booster_release_save_check', '_ran_booster_release_save_nonce' ), array( $forged, $nonce ) ) );
				'plugin' === $type ? $dash->get_plugins() : $dash->get_themes();
			}
			self::assertCount( 1, $calls->getArrayCopy() );
		}

		// Failed ticket write, forged failed sentinel, and evicted ticket make zero provider calls.
		foreach ( array( array( 'plugin', 'example/example.php' ), array( 'theme', 'example-theme' ) ) as list( $type, $id ) ) {
			$GLOBALS['ran_booster_dashboard_test_transients'] = array();
			$pkg     = $this->managed_package( $id, 'Example', 'repo-42', source: PackageSource::RELEASE_ASSET, credential_id: 'edited-cred' );
			$plugins = $this->createStub( PluginRepository::class );
			$themes  = $this->createStub( ThemeRepository::class );
			'plugin' === $type ? $plugins->method( 'booster_plugin_from_file' )->willReturn( $pkg ) : $themes->method( 'booster_theme_from_stylesheet' )->willReturn( $pkg );
			$track = $this->createMock( NativeReleaseTrackingFacade::class );
			$track->expects( self::never() )->method( 'refresh_after_save' );
			$track->method( 'status' )->willReturn( new ReleaseTrackingStatus( $type, $id, PackageSource::RELEASE_ASSET->value, 1, 'repo-42', 'manual', new ReleaseTrackingEligibility( ReleaseTrackingEligibility::ELIGIBLE ) ) );
			$rm    = new ReleaseManagementControls( $track, $this->createStub( NativeProspectiveReleaseFacade::class ), static fn (): ProspectiveReleaseResult => ProspectiveReleaseResult::failure( 'unavailable' ) );
			$saved = array_combine( array( 'package', 'ran_booster_result', 'ran_booster_package', '_ran_booster_notice_nonce' ), array( $id, 'edit', $id, \RAN\wp_create_nonce( 'ran-booster-package-success|' . $type . '|edit|' . $id ) ) );
			try {
				$GLOBALS['ran_booster_dashboard_test_transient_write_failure'] = true;
				$failed_check = PackageAdminController::release_check_args( $pkg, $type );
				$GLOBALS['ran_booster_dashboard_test_transient_write_failure'] = false;
				self::assertSame( 'failed', $failed_check['ran_booster_release_save_check'] );
				$dash = $this->dashboard( $this->throwing_secrets(), plugins: $plugins, themes: $themes, release_management: $rm );
				$_GET = array_replace( $saved, $failed_check );
				$res  = 'plugin' === $type ? $dash->get_plugins()['data'] : $dash->get_themes()['data'];
				self::assertSame( 'error', $dash->messages[0]['type'] );
				self::assertStringContainsString( 'The release check could not start.', $dash->messages[0]['message'] );
				self::assertTrue( $res['package_source']['advanced_open'] );

				$dash->messages = array();
				$_GET           = array_replace( $saved, array_combine( array( 'ran_booster_release_save_check', '_ran_booster_release_save_nonce' ), array( 'failed', 'forged-nonce' ) ) );
				$unsigned       = 'plugin' === $type ? $dash->get_plugins()['data'] : $dash->get_themes()['data'];
				self::assertFalse( $unsigned['package_source']['advanced_open'] );

				$evicted_check                                    = PackageAdminController::release_check_args( $pkg, $type );
				$GLOBALS['ran_booster_dashboard_test_transients'] = array();
				$evicted_dash                                     = $this->dashboard( $this->throwing_secrets(), plugins: $plugins, themes: $themes, release_management: $rm );
				$_GET    = array_replace( $saved, $evicted_check );
				$evicted = 'plugin' === $type ? $evicted_dash->get_plugins()['data'] : $evicted_dash->get_themes()['data'];
				self::assertSame( 'warning', $evicted_dash->messages[0]['type'] );
				self::assertStringContainsString( 'Releases were not checked.', $evicted_dash->messages[0]['message'] );
				self::assertTrue( $evicted['package_source']['advanced_open'] );
			} finally {
				$GLOBALS['ran_booster_dashboard_test_transient_write_failure'] = false;
			}
		}
	}
}
