<?php
/**
 * Dashboard post-save release check concurrency, notice link/title/capability gating, replay suppression, and ticket tests.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin\DashboardRouting;

use RAN\AddOn\ReleaseTracking\{NativeProspectiveReleaseFacade, NativeReleaseTrackingFacade, ProspectiveReleaseResult, ReleaseTrackingEligibility, ReleaseTrackingResult, ReleaseTrackingStatus};
use RAN\Admin\Feedback\FeedbackFlash;
use RAN\Admin\{PackageAdminController, PackageEditCheckCoordinator, PackagePagePresenter, PackageRepositoryBranchCheckService, ProviderRepositoryInventoryPresenter};
use RAN\Admin\ReleaseManagement\ReleaseManagementControls;
use RAN\Deployment\RepositoryBranchCheckEvidenceStore;
use RAN\PackageSource;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\Settings\PublicRepositoryLookupProfileStore;
use RAN\Storage\{PluginRepository, ThemeRepository};
use RAN\WordPress\WordPressUpdaterLock;

final class DashboardPostSaveReleaseCheckNoticeTest extends DashboardIndexRoutingTestCase {

	public function test_post_save_release_check_concurrency_notices_links_capabilities_and_replay_suppression(): void {
		$GLOBALS['ran_booster_test_capabilities'] = array(
			'manage_options' => true,
			'update_plugins' => true,
			'update_themes'  => true,
		);
		/** @var list<array{'plugin'|'theme', string, string, string, string}> $cases */
		$cases = array(
			array( 'plugin', 'example/example.php', 'release_current', '', '' ),
			array( 'theme', 'example-theme', 'refresh_rejected', 'warning', 'cannot be used' ),
			array( 'plugin', 'example/example.php', 'refresh_check_failed', 'error', 'release check failed' ),
			array( 'theme', 'example-theme', 'refresh_check_failed', 'error', 'release check failed' ),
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
			$saved = array(
				'package'                   => $id,
				'ran_booster_result'        => 'edit',
				'ran_booster_package'       => $id,
				'_ran_booster_notice_nonce' => \RAN\wp_create_nonce( 'ran-booster-package-success|' . $type . '|edit|' . $id ),
			);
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
						$this->check_row = array(
							'id'         => 1,
							'status'     => 'succeeded',
							'reason'     => 'no_newer_candidate',
							'checked_at' => 1700000000,
						);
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
			$saved_prefix = 'theme' === $type ? 'Theme saved.' : 'Plugin saved.';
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
					self::assertStringContainsString( '<a href="', (string) ( $n['title'] ?? '' ) );
					self::assertStringContainsString( '#ran-booster-advanced-source-settings', (string) ( $n['title'] ?? '' ) );
					self::assertStringContainsString( $saved_prefix, (string) ( $n['title'] ?? '' ) );
					self::assertStringContainsString( 'notice-error', $rendered );
					self::assertStringContainsString( $saved_prefix, $rendered );
				} else {
					self::assertTrue( $n['summary_only'] ?? false );
					self::assertStringContainsString( $saved_prefix, (string) $n['message'] );
					self::assertStringContainsString( $snippet, (string) $n['message'] );
					$expect_activity = 'refresh_rejected' === $code;
					self::assertSame( $expect_activity ? 'View activity' : 'Release readiness', $n['action_label'] ?? null );
					if ( $expect_activity ) {
						self::assertSame( FeedbackFlash::activity_url( 'gh', $type, $id ), $n['action_url'] ?? null );
					} else {
						self::assertStringEndsWith( '#ran-booster-advanced-source-settings', (string) ( $n['action_url'] ?? '' ) );
						self::assertNotSame( FeedbackFlash::activity_url( 'gh', $type, $id ), $n['action_url'] ?? null );
					}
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
				$_GET = array_replace(
					$saved,
					array(
						'ran_booster_release_save_check'  => $forged,
						'_ran_booster_release_save_nonce' => $nonce,
					)
				);
				'plugin' === $type ? $dash->get_plugins() : $dash->get_themes();
			}
			self::assertCount( 1, $calls->getArrayCopy() );
		}

		// Without manage_options, release_save_check_notice() falls back from View activity to Release readiness.
		$GLOBALS['ran_booster_test_capabilities'] = array(
			'manage_options' => false,
			'update_themes'  => true,
		);
		$theme_pkg                                = $this->managed_package( 'example-theme', 'Example', 'repo-42', source: PackageSource::RELEASE_ASSET, credential_id: 'edited-cred' );
		$providers                                = new ProviderRegistry();
		$coordinator                              = new PackageEditCheckCoordinator(
			new PackageRepositoryBranchCheckService( $providers, new PublicRepositoryLookupProfileStore(), new RepositoryBranchCheckEvidenceStore(), $this->createStub( WordPressUpdaterLock::class ) ),
			new ProviderRepositoryInventoryPresenter( $providers, $this->throwing_secrets() ),
			$this->createStub( PluginRepository::class ),
			$this->createStub( ThemeRepository::class )
		);
		$unprivileged                             = $coordinator->release_save_check_notice( PackagePagePresenter::theme(), $theme_pkg, 'example-theme', 'refresh_rejected', array() );
		self::assertIsArray( $unprivileged );
		self::assertStringContainsString( 'Theme saved.', $unprivileged['message'] );
		self::assertSame( 'Release readiness', $unprivileged['action_label'] ?? null );
		self::assertStringEndsWith( '#ran-booster-advanced-source-settings', (string) ( $unprivileged['action_url'] ?? '' ) );
		self::assertNotSame( FeedbackFlash::activity_url( 'gh', 'theme', 'example-theme' ), $unprivileged['action_url'] ?? null );
	}

	public function test_post_save_release_check_ticket_write_failure_forged_sentinel_and_eviction(): void {
		$GLOBALS['ran_booster_test_capabilities'] = array(
			'manage_options' => true,
			'update_plugins' => true,
			'update_themes'  => true,
		);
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
			$saved = array(
				'package'                   => $id,
				'ran_booster_result'        => 'edit',
				'ran_booster_package'       => $id,
				'_ran_booster_notice_nonce' => \RAN\wp_create_nonce( 'ran-booster-package-success|' . $type . '|edit|' . $id ),
			);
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
				$_GET           = array_replace(
					$saved,
					array(
						'ran_booster_release_save_check'  => 'failed',
						'_ran_booster_release_save_nonce' => 'forged-nonce',
					)
				);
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
