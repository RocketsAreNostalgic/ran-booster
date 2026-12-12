<?php
/**
 * Dispatcher tests for PackageAdminController authorization, branch operations, and status headers.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

require_once dirname( __DIR__ ) . '/Support/WPError.php';
require_once dirname( __DIR__ ) . '/Support/RepositoryAdminWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Deployment/PackageMutationGuardWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Deployment/AttemptRepositoryDatabase.php';
require_once __DIR__ . '/DashboardRoutingWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Activity/ActivityConnection.php';
require_once dirname( __DIR__ ) . '/Activity/ActivityWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Support/InMemoryPublicRepositoryLookupProfileStore.php';

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\AbstractPackage;
use RAN\Admin\BulkPackageAction;
use RAN\Admin\BulkPackageResult;
use RAN\Admin\ManagedPackageWebhookAuthorityResolver;
use RAN\Admin\PackageAdminController;
use RAN\Admin\PackageRepositoryRequestResolver;
use RAN\Admin\PublicRepositoryLookupProfileStore;
use RAN\Dashboard;
use RAN\Dispatcher;
use RAN\ManagedRepository;
use RAN\Package;
use RAN\RepositoryProvider\CredentialedPublicRepositoryBrowser;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\PublicRepositoryBrowseMetadata;
use RAN\RepositoryProvider\RepositoryBrowseRequest;
use RAN\RepositoryProvider\RepositoryBrowseResult;
use RAN\RepositoryProvider\RepositoryDescriptor;
use RAN\RepositoryProvider\RepositoryLookupRequest;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\Secrets\SecretsFile;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\WordPress\WordPressUpdaterLock;
use RAN\Tests\RepositoryProvider\Support\ExternalFixtureProvider;
use RAN\Tests\Support\InMemoryPublicRepositoryLookupProfileStore;
use WP_Error;

require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

final class PackageAdminControllerDispatcherTest extends TestCase {

	use \RAN\Tests\Support\CapturesBoosterLog;

	/** @return iterable<string,array{string,bool,string}> */
	public static function unavailable_save_branches(): iterable {
		foreach ( array( 'ref_not_found', 'redirect_blocked' ) as $reason ) {
			foreach ( array( false, true ) as $after_lookup ) {
				foreach ( array( 'plugin', 'theme' ) as $type ) {
					yield $reason . ( $after_lookup ? ' branch ' : ' repository ' ) . $type => array( $reason, $after_lookup, $type );
				}
			}
		}
	}

	#[DataProvider( 'unavailable_save_branches' )]
	public function test_missing_and_redirected_branches_refuse_save_without_fallback( string $reason, bool $after_lookup, string $type ): void {
		$package   = EditBoundaryPackage::make( 'plugin' === $type ? 'fixture/fixture.php' : 'fixture', 'gh' );
		$providers = new ProviderRegistry( array( new FailingLookupProvider( 503, new \RAN\RepositoryProvider\ProviderFailure( $reason, 503 ), $after_lookup ) ) );
		$dashboard = $this->createMock( Dashboard::class );
		$dashboard->expects( self::never() )->method( 'post_package_operation' );
		$expected = 'ref_not_found' === $reason ? 'The selected branch could not be found. Check the branch name on the provider.' : 'The Git provider redirected the request somewhere that is not allowed.';
		$dashboard->expects( self::once() )->method( 'add_failure_message' )->with( self::callback( static fn ( mixed $message ): bool => $message instanceof WP_Error && $expected === $message->get_error_message() ) );
		$request               = $this->unchanged_edit_request();
		$request['stylesheet'] = 'fixture';
		$result                = ( new PackageAdminController( repositories: new PackageRepositoryRequestResolver( $providers ), plugins: new EditBoundaryPluginRepository( $package ), themes: new EditBoundaryThemeRepository( $package ), providers: $providers ) )->manage( $dashboard, 'edit-' . $type, $request, true );
		self::assertFalse( $result );
	}

	public function test_a_transient_branch_failure_never_saves_a_changed_branch(): void {
		$package   = EditBoundaryPackage::make( 'fixture/fixture.php', 'gh' );
		$providers = new ProviderRegistry( array( new FailingLookupProvider( 0, new \RAN\RepositoryProvider\ProviderFailure( 'rate_limited', retry_after: 60 ), true ) ) );
		$dashboard = $this->createMock( Dashboard::class );
		$dashboard->expects( self::once() )->method( 'add_failure_message' );
		$dashboard->expects( self::never() )->method( 'post_package_operation' );
		$result = ( new PackageAdminController( repositories: new PackageRepositoryRequestResolver( $providers ), plugins: new EditBoundaryPluginRepository( $package ), themes: new EditBoundaryThemeRepository( $package ), providers: $providers ) )->manage( $dashboard, 'edit-plugin', array_merge( $this->unchanged_edit_request(), array( 'branch' => 'renamed' ) ), true );
		self::assertFalse( $result );
	}

	public function test_a_release_managed_package_saves_without_branch_verification(): void {
		$package = EditBoundaryPackage::make( 'fixture/fixture.php', 'gh' );
		$package->set_source( \RAN\PackageSource::RELEASE_ASSET, 1 );
		$providers = new ProviderRegistry( array( new FailingLookupProvider( 404, new \RAN\RepositoryProvider\ProviderFailure( 'ref_not_found', 404 ), true ) ) );
		$dashboard = $this->createMock( Dashboard::class );
		$dashboard->expects( self::never() )->method( 'add_failure_message' );
		$dashboard->expects( self::once() )->method( 'post_package_operation' )->willReturn( 'https://example.test/redirect' );
		$result = ( new PackageAdminController( repositories: new PackageRepositoryRequestResolver( $providers ), plugins: new EditBoundaryPluginRepository( $package ), themes: new EditBoundaryThemeRepository( $package ), providers: $providers ) )->manage( $dashboard, 'edit-plugin', $this->unchanged_edit_request(), true );
		self::assertSame( 'https://example.test/redirect', $result );
	}

	public function test_release_managed_credential_edit_refuses_a_definite_failure_for_plugins_and_themes(): void {
		foreach ( array( 'plugin', 'theme' ) as $type ) {
			$identifier = 'plugin' === $type ? 'fixture/fixture.php' : 'fixture';
			$package    = EditBoundaryPackage::make( $identifier, 'gh', true, 'old-profile' );
			$package->set_source( \RAN\PackageSource::RELEASE_ASSET, 2 );
			$provider  = new FailingLookupProvider( 401 );
			$providers = new ProviderRegistry( array( $provider ) );
			$dashboard = $this->createMock( Dashboard::class );
			$dashboard->expects( self::once() )->method( 'add_failure_message' );
			$dashboard->expects( self::never() )->method( 'post_package_operation' );

			$request = array_merge(
				$this->unchanged_edit_request(),
				array(
					'action'                 => 'edit-' . $type,
					'file'                   => 'fixture/fixture.php',
					'stylesheet'             => 'fixture',
					'credential_id'          => 'new-rejected-profile',
					'expected_credential_id' => 'old-profile',
					'deployment_policy'      => 'manual',
				)
			);

			$result = ( new PackageAdminController( repositories: new PackageRepositoryRequestResolver( $providers ), plugins: new EditBoundaryPluginRepository( $package ), themes: new EditBoundaryThemeRepository( $package ), providers: $providers ) )->manage( $dashboard, 'edit-' . $type, $request, true );

			self::assertFalse( $result, $type );
			self::assertSame( 1, $provider->lookups, $type );
		}
	}

	/** @return array<string, array{string, string, int, ?string}> */
	public static function disabled_unchanged_saves(): array {
		return array(
			'missing branch, plugin'          => array( 'plugin', 'branch', 404, 'ref_not_found' ),
			'rejected credential, plugin'     => array( 'plugin', 'branch', 401, null ),
			'missing repository, theme'       => array( 'theme', 'branch', 404, null ),
			'rejected credential, on release' => array( 'plugin', 'release_asset', 401, null ),
		);
	}

	#[DataProvider( 'disabled_unchanged_saves' )]
	public function test_choosing_disabled_saves_an_unchanged_source_from_the_stored_record_without_asking_the_provider( string $type, string $source, int $code, ?string $reason ): void {
		$package = EditBoundaryPackage::make( 'plugin' === $type ? 'fixture/fixture.php' : 'fixture', 'gh' );
		if ( 'release_asset' === $source ) {
			$package->set_source( \RAN\PackageSource::RELEASE_ASSET, 1 );
		}
		$provider  = new FailingLookupProvider( $code, null === $reason ? null : new \RAN\RepositoryProvider\ProviderFailure( $reason, $code ), 'ref_not_found' === $reason );
		$providers = new ProviderRegistry( array( $provider ) );
		$dashboard = $this->createMock( Dashboard::class );
		$dashboard->expects( self::never() )->method( 'add_failure_message' );
		$dashboard->expects( self::once() )
			->method( 'post_package_operation' )
			->with(
				'edit-' . $type,
				self::callback(
					static fn ( array $resolved ): bool => 'updates_disabled' === $resolved['repository_check_skipped']
						&& 'disabled' === $resolved['deployment_policy']
						&& 'repository-id' === $resolved['provider_repository_id']
						&& 'main' === $resolved['branch']
				)
			)
			->willReturn( 'https://example.test/redirect' );
		$request = array_merge(
			$this->unchanged_edit_request(),
			array(
				'action'            => 'edit-' . $type,
				'stylesheet'        => 'fixture',
				'deployment_policy' => 'disabled',
			)
		);

		$this->start_log_capture();
		try {
			$result = ( new PackageAdminController( repositories: new PackageRepositoryRequestResolver( $providers ), plugins: new EditBoundaryPluginRepository( $package ), themes: new EditBoundaryThemeRepository( $package ), providers: $providers ) )->manage( $dashboard, 'edit-' . $type, $request, true );
			$lines  = $this->captured_log_lines();
		} finally {
			$this->stop_log_capture();
		}

		self::assertSame( 'https://example.test/redirect', $result );
		self::assertSame( 0, $provider->lookups, 'A deleted branch or rejected credential cannot block choosing Disabled.' );
		self::assertSame( array( '[ran-booster] package repository check skipped {"event":"package_repository_check_skipped","operation":"edit-' . $type . '","outcome_code":"updates_disabled","step":"package_repository_resolve"}' ), $lines );
	}

	/** @return array<string, array{array<string, string>}> */
	public static function saves_that_still_check(): array {
		return array(
			'Disabled, changed repository'      => array( array( 'repository' => 'owner/other' ) ),
			'Disabled, changed credential'      => array( array( 'credential_id' => 'other-profile' ) ),
			'Disabled, changed subfolder'       => array( array( 'subdirectory' => 'packages/fixture' ) ),
			'Disabled, reinstall requested'     => array( array( 'reinstall_after_save' => '1' ) ),
			'Disabled, empty branch'            => array( array( 'branch' => '' ) ),
			'Disabled, empty branch, reinstall' => array(
				array(
					'branch'               => '',
					'reinstall_after_save' => '1',
				),
			),
			'Manual, unchanged'                 => array( array( 'deployment_policy' => 'manual' ) ),
		);
	}

	public function test_a_changed_branch_on_a_disabled_save_refuses_before_asking_the_provider(): void {
		$package   = EditBoundaryPackage::make( 'fixture/fixture.php', 'gh', true, 'deployment-profile' );
		$provider  = new FailingLookupProvider( 401 );
		$providers = new ProviderRegistry( array( $provider ) );
		$captured  = null;
		$dashboard = $this->createMock( Dashboard::class );
		$dashboard->expects( self::once() )
			->method( 'add_message' )
			->with(
				self::callback(
					static function ( mixed $message ) use ( &$captured ): bool {
						$captured = $message;
						return $message instanceof \WP_Error;
					}
				)
			);
		$dashboard->expects( self::never() )->method( 'add_failure_message' );
		$dashboard->expects( self::never() )->method( 'post_package_operation' );
		$request = array_merge(
			$this->unchanged_edit_request(),
			array(
				'branch'            => 'renamed',
				'credential_id'     => 'deployment-profile',
				'deployment_policy' => 'disabled',
			)
		);

		$result = ( new PackageAdminController( repositories: new PackageRepositoryRequestResolver( $providers ), plugins: new EditBoundaryPluginRepository( $package ), themes: new EditBoundaryThemeRepository( $package ), providers: $providers ) )->manage( $dashboard, 'edit-plugin', $request, true );

		self::assertFalse( $result );
		self::assertSame( 0, $provider->lookups, 'An explicit branch change under Disabled refuses before asking the provider.' );
		self::assertInstanceOf( \WP_Error::class, $captured );
		self::assertSame( 'ran_booster_branch_change_updates_disabled', $captured->get_error_code() );
		self::assertStringContainsString( 'Updates are set to Disabled', $captured->get_error_message() );
	}

	/** @param array<string, string> $change */
	#[DataProvider( 'saves_that_still_check' )]
	public function test_a_changed_source_or_another_policy_still_checks_the_provider( array $change ): void {
		// A private package, so a requested branch check goes straight to the provider.
		$package   = EditBoundaryPackage::make( 'fixture/fixture.php', 'gh', true, 'deployment-profile' );
		$provider  = new FailingLookupProvider( 401 );
		$providers = new ProviderRegistry( array( $provider ) );
		$dashboard = $this->createMock( Dashboard::class );
		$dashboard->expects( self::once() )->method( 'add_failure_message' );
		$dashboard->expects( self::never() )->method( 'post_package_operation' );
		$request = array_merge(
			$this->unchanged_edit_request(),
			array(
				'credential_id'     => 'deployment-profile',
				'deployment_policy' => 'disabled',
			),
			$change
		);

		$_POST['_ran_booster_reinstall_nonce'] = 'test-nonce'; // The reinstall form carries its own nonce field.
		try {
			$result = ( new PackageAdminController( repositories: new PackageRepositoryRequestResolver( $providers ), plugins: new EditBoundaryPluginRepository( $package ), themes: new EditBoundaryThemeRepository( $package ), providers: $providers ) )->manage( $dashboard, 'edit-plugin', $request, true );
		} finally {
			unset( $_POST['_ran_booster_reinstall_nonce'] );
		}

		self::assertFalse( $result );
		self::assertSame( 1, $provider->lookups );
	}

	public function test_an_empty_branch_on_a_disabled_save_asks_the_provider_and_logs_no_skipped_check(): void {
		$package   = EditBoundaryPackage::make( 'fixture/fixture.php', 'gh' );
		$provider  = new FailingLookupProvider( 401 );
		$providers = new ProviderRegistry( array( $provider ) );
		$dashboard = $this->createMock( Dashboard::class );
		$dashboard->expects( self::once() )->method( 'add_failure_message' );
		$dashboard->expects( self::never() )->method( 'post_package_operation' );
		$request = array_merge(
			$this->unchanged_edit_request(),
			array(
				'branch'            => '',
				'deployment_policy' => 'disabled',
			)
		);

		$this->start_log_capture();
		try {
			$result = ( new PackageAdminController( repositories: new PackageRepositoryRequestResolver( $providers ), plugins: new EditBoundaryPluginRepository( $package ), themes: new EditBoundaryThemeRepository( $package ), providers: $providers ) )->manage( $dashboard, 'edit-plugin', $request, true );
			$lines  = $this->captured_log_lines();
		} finally {
			$this->stop_log_capture();
		}

		self::assertFalse( $result );
		self::assertSame( 1, $provider->lookups, 'An empty branch needs the provider to name the default branch.' );
		self::assertSame( array(), array_values( array_filter( $lines, static fn ( string $line ): bool => str_contains( $line, 'package_repository_check_skipped' ) ) ), 'The skipped-check line is written only when the provider was not asked.' );
	}

	public function test_a_rate_limited_save_with_an_empty_branch_saves_nothing_and_says_so(): void {
		$package   = EditBoundaryPackage::make( 'fixture/fixture.php', 'gh' );
		$providers = new ProviderRegistry( array( new FailingLookupProvider( 429 ) ) );
		$dashboard = $this->createMock( Dashboard::class );
		$dashboard->expects( self::once() )
			->method( 'add_failure_message' )
			->with(
				self::callback(
					static fn ( mixed $message ): bool => $message instanceof WP_Error
						&& 'GitHub is limiting lookups from this site. Try again later. Nothing was saved.' === $message->get_error_message()
				)
			);
		$dashboard->expects( self::never() )->method( 'post_package_operation' );

		$result = ( new PackageAdminController(
			repositories: new PackageRepositoryRequestResolver( $providers ),
			plugins: new EditBoundaryPluginRepository( $package ),
			themes: new EditBoundaryThemeRepository( $package ),
			providers: $providers
		) )->manage( $dashboard, 'edit-plugin', array_merge( $this->unchanged_edit_request(), array( 'branch' => '' ) ), true );

		self::assertFalse( $result );
	}

	public function test_manual_working_copy_copy_requires_one_exact_core_activity_record(): void {
		$GLOBALS['ran_booster_activity_options'] = array( \RAN\Activity\ActivityStore::VERSION_OPTION => \RAN\Activity\ActivityStore::SCHEMA_VERSION );
		$db                                      = new \RAN\Tests\Activity\ActivityConnection();
		$correlation                             = str_repeat( 'a', 32 );
		$facts                                   = wp_json_encode(
			array(
				'branch_refusal'                 => 'target_is_working_copy',
				'deployment_attempt_id'          => 17,
				'deployment_source'              => 'manual',
				'deployment_state'               => 'failed',
				'deployment_outcome'             => 'policy_blocked',
				'deployment_mutation_started_at' => null,
			)
		);
		$row                                     = array(
			'correlation'  => $correlation,
			'provenance'   => 'core',
			'operation'    => 'update',
			'subject_type' => 'plugin',
			'status'       => 'failed',
			'reason'       => 'policy_blocked',
			'facts'        => $facts,
		);
		$presenter                               = new \RAN\Admin\DeploymentAdminPresenter( activity_store: new \RAN\Activity\ActivityStore( $db ) );
		$db->read_results                        = array( array( $row ) );
		$result                                  = $presenter->deployment_failure( 'policy_blocked', $correlation, 'update-plugin' );
		self::assertNotNull( $result );
		self::assertSame( 400, $GLOBALS['ran_booster_test_status_header'] );
		self::assertStringContainsString( 'version-controlled working copy', $result['message']['message'] );
		self::assertSame(
			array(
				'correlation_id' => $correlation,
				'operation'      => 'update-plugin',
				'step'           => 'manual_package_operation',
				'outcome_code'   => 'policy_blocked',
			),
			$result['context']
		);
		foreach ( array( array(), array( $row, $row ), array( array_replace( $row, array( 'provenance' => 'provider' ) ) ), array( array_replace( $row, array( 'operation' => 'install' ) ) ), array( array_replace( $row, array( 'status' => 'succeeded' ) ) ), array( array_replace( $row, array( 'correlation' => str_repeat( 'b', 32 ) ) ) ), array( array_replace( $row, array( 'facts' => '{}' ) ) ) ) as $rows ) {
			$db->read_results = array( $rows );
			$fallback         = $presenter->deployment_failure( 'policy_blocked', $correlation, 'update-plugin' );
			self::assertStringContainsString( 'A package update policy blocked', $fallback['message']['message'] ?? '' );
		}
	}

	public function test_a_paused_refusal_links_the_setting_says_no_files_were_changed_and_logs_only_its_code(): void {
		$captured = $this->paused_refusal();

		self::assertIsArray( $captured[0] );
		self::assertSame( 'warning', $captured[0]['type'] ?? null );
		self::assertSame( 'ran_booster_refused_source_paused', $captured[0]['code'] ?? null );
		self::assertSame( 'Updates are paused by a <a href="https://example.test/wp-admin/admin.php?page=ran-booster-settings#ran-booster-general-branch_sources">site setting</a>. No files were changed.', $captured[0]['message'] ?? null );
		self::assertSame( 'package_update_failed', $captured[0]['feedback'] ?? null );
		self::assertSame(
			array(
				'operation'    => 'update-plugin',
				'outcome_code' => 'source_paused',
				'step'         => 'manual_package_operation',
			),
			$captured[1]
		);
	}

	public function test_a_paused_refusal_stays_plain_for_a_user_who_cannot_open_the_setting(): void {
		$GLOBALS['ran_booster_test_capabilities'] = array( 'manage_options' => false );
		$captured                                 = $this->paused_refusal();

		self::assertIsArray( $captured[0] );
		self::assertSame( 'warning', $captured[0]['type'] ?? null );
		self::assertSame( 'ran_booster_refused_source_paused', $captured[0]['code'] ?? null );
		self::assertSame( 'package_update_failed', $captured[0]['feedback'] ?? null );
		self::assertSame( 'Updates are paused by a site setting. No files were changed.', $captured[0]['message'] ?? null );
	}

	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_a_paused_refusal_links_the_setting_on_the_network_admin_on_multisite(): void {
		$GLOBALS['ran_booster_dashboard_test_multisite'] = true;
		$captured                                        = $this->paused_refusal();

		self::assertIsArray( $captured[0] );
		self::assertSame( 'warning', $captured[0]['type'] ?? null );
		self::assertStringContainsString( '<a href="https://example.test/wp-admin/network/admin.php?page=ran-booster-settings#ran-booster-general-branch_sources">site setting</a>', (string) ( $captured[0]['message'] ?? '' ) );
	}

	public function test_a_paused_refusal_renders_with_warning_intent_and_never_error_intent(): void {
		foreach ( array( 'update-plugin', 'update-theme', 'edit-plugin' ) as $action ) {
			$captured = $this->paused_refusal( $action );
			self::assertIsArray( $captured[0], $action );
			self::assertSame( 'warning', $captured[0]['type'] ?? null, $action );

			$messages = array( $captured[0] );
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/notices.php';
			$html = (string) ob_get_clean();

			self::assertStringContainsString( 'notice-warning', $html, $action );
			self::assertStringContainsString( 'is-warning', $html, $action );
			self::assertStringContainsString( 'data-ran-booster-ui-notice-intent="warning"', $html, $action );
			self::assertStringContainsString( 'role="status"', $html, $action );
			self::assertStringNotContainsString( 'notice-error', $html, $action );
			self::assertStringNotContainsString( 'is-error', $html, $action );
			self::assertStringNotContainsString( 'data-ran-booster-ui-notice-intent="error"', $html, $action );
			self::assertStringNotContainsString( 'role="alert"', $html, $action );
		}
	}

	/** @return array{0: \WP_Error|array<string, mixed>|null, 1: array<string, string>} */
	private function paused_refusal( string $action = 'update-plugin' ): array {
		$captured = array( null, array() );
		$result   = ( new \ReflectionMethod( PackageAdminController::class, 'coded_refusal' ) )->invoke(
			new PackageAdminController(),
			$action,
			'source_paused',
			static function ( \WP_Error|array $message, array $context ) use ( &$captured ): void {
				$captured = array( $message, $context );
			}
		);
		self::assertFalse( $result );

		return $captured;
	}

	public function test_a_refused_bulk_action_names_the_refusing_lock_owner_on_its_signed_result_page(): void {
		$previous_database = $GLOBALS['wpdb'] ?? null;
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- The real updater lock reads its row through this isolated fake.
		$GLOBALS['wpdb'] = new \RAN\Tests\Deployment\AttemptRepositoryDatabase();
		$_POST           = array();
		WordPressUpdaterLock::take_refusal();
		try {
			$token = ( new WordPressUpdaterLock() )->acquire();
			self::assertNull( ( new WordPressUpdaterLock() )->try_acquire_without_reclaim() );
			$controller = new PackageAdminController();
			// A non-lock bulk error never names the holder of a refusal left over from earlier in the request.
			$url = $controller->bulk_redirect( 'plugin', BulkPackageResult::error( BulkPackageAction::QUEUE_UPDATE, 2, 'credential_unavailable' ), array() );
			self::assertStringNotContainsString( 'ran_booster_bulk_lock', $url );
			$url = $controller->bulk_redirect( 'plugin', BulkPackageResult::error( BulkPackageAction::QUEUE_UPDATE, 2, 'unavailable' ), array() );
			self::assertNull( WordPressUpdaterLock::take_refusal() );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- The test reconstructs the signed redirect query.
			parse_str( (string) parse_url( $url, PHP_URL_QUERY ), $query );
			self::assertSame( $token, $query['ran_booster_bulk_lock'] ?? null );
			// A different token edited into the signed result fails its nonce, so it names nothing and shows nothing.
			foreach ( array(
				$token                                => 1,
				'1700000000.' . str_repeat( '9', 27 ) => 0,
			) as $lock_token => $named ) {
				$_GET      = array( 'ran_booster_bulk_lock' => (string) $lock_token ) + $query;
				$dashboard = $this->createMock( Dashboard::class );
				$dashboard->expects( self::exactly( $named ) )->method( 'name_refusing_lock_owner' )->with( $token );
				$codes = array();
				$controller->add_bulk_notice(
					$dashboard,
					'plugin',
					static function ( array $message ) use ( &$codes ): void {
						$codes[] = $message['code'];
					}
				);
				self::assertSame( 1 === $named ? array( 'ran_booster_bulk_unavailable' ) : array(), $codes );
			}
		} finally {
			WordPressUpdaterLock::take_refusal();
			$_GET = array();
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore the database boundary replaced above.
			$GLOBALS['wpdb'] = $previous_database;
		}
	}

	public function test_refusal_copy_with_a_link_reaches_the_notice_as_markup_and_keeps_the_log_context_to_codes(): void {
		$captured = array();
		$result   = ( new \ReflectionMethod( PackageAdminController::class, 'coded_refusal' ) )->invoke(
			new PackageAdminController(),
			'install-plugin',
			'provider_failed',
			static function ( \WP_Error|array $message, array $context ) use ( &$captured ): void {
				$captured = array( $message, $context );
			}
		);

		self::assertFalse( $result );
		self::assertInstanceOf( \WP_Error::class, $captured[0] );
		self::assertSame( 'ran_booster_refused_provider_failed', $captured[0]->get_error_code() );
		self::assertSame(
			array(
				'operation'    => 'install-plugin',
				'outcome_code' => 'provider_failed',
				'step'         => 'manual_package_operation',
			),
			$captured[1]
		);

		$messages = array(
			array(
				'type'    => 'error',
				'code'    => $captured[0]->get_error_code(),
				'message' => $captured[0]->get_error_message(),
			),
		);
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/notices.php';
		$html = (string) ob_get_clean();

		self::assertSame( 1, substr_count( $html, 'panel=logging">Troubleshooting logging</a>' ) );
		self::assertStringNotContainsString( '&lt;a', $html );
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		$_POST                     = array();
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$GLOBALS['ran_booster_package_mutation_guard_multisite'] = false;
		$GLOBALS['ran_booster_test_capability_checks']           = array();
		$GLOBALS['ran_booster_test_nonce_checks']                = array();
		$GLOBALS['ran_booster_test_capabilities']                = array();
		$GLOBALS['ran_booster_test_nonce_valid']                 = true;
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
		$_POST = array();
		unset( $_SERVER['REQUEST_METHOD'] );
		unset(
			$GLOBALS['ran_booster_package_mutation_guard_multisite'],
			$GLOBALS['ran_booster_test_capability_checks'],
			$GLOBALS['ran_booster_test_nonce_checks'],
			$GLOBALS['ran_booster_test_capabilities'],
			$GLOBALS['ran_booster_test_nonce_valid']
		);
	}

	public function test_return_context_is_bounded_and_belongs_to_the_current_package_type(): void {
		$dashboard = ( new \ReflectionClass( Dashboard::class ) )->newInstanceWithoutConstructor();
		$method    = new \ReflectionMethod( Dashboard::class, 'package_return_context' );
		$_GET      = array(
			'return_type'     => 'plugin',
			'return_s'        => '  release  ',
			'return_provider' => 'GH!',
			'return_source'   => 'release_asset',
			'return_policy'   => 'automatic',
			'provider'        => 'bb',
			'return_url'      => 'https://evil.test/',
		);
		self::assertSame(
			array(
				's'        => 'release',
				'provider' => 'gh',
				'source'   => 'release_asset',
				'policy'   => 'automatic',
			),
			$method->invoke( $dashboard, 'plugin' )
		);
		self::assertSame( array(), $method->invoke( $dashboard, 'theme' ) );
		$_GET['return_source'] = array( 'branch' );
		$_GET['return_policy'] = 'invalid';
		$_GET['return_s']      = array( 'invalid' );
		self::assertSame( array( 'provider' => 'gh' ), $method->invoke( $dashboard, 'plugin' ) );
		$_GET = array();
	}

	public function test_recovery_is_post_only_and_checks_exact_confirmation_nonce(): void {
		$dashboard = $this->createMock( Dashboard::class );
		$dashboard->expects( self::once() )->method( 'add_failure_message' );
		$controller = new PackageAdminController();
		$request    = array(
			'identifier'              => 'example/example.php',
			'adoption_token'          => 'gh:1:11111111-1111-4111-8111-111111111111',
			'digest'                  => 'row',
			'installed_digest'        => 'files',
			'confirm_package_removal' => '0',
		);
		self::assertFalse( $controller->manage( $dashboard, 'recover-plugin', $request, false ) );
		self::assertSame( array(), $GLOBALS['ran_booster_test_nonce_checks'] );
		self::assertFalse( $controller->manage( $dashboard, 'recover-plugin', $request, true ) );
		self::assertSame( array( 'manage_options', 'update_plugins' ), $GLOBALS['ran_booster_test_capability_checks'] );
		self::assertSame( array( PackageAdminController::recovery_action( 'plugin', $request['identifier'], $request['adoption_token'], 'row', 'files' ) ), $GLOBALS['ran_booster_test_nonce_checks'] );
	}

	/** @return array<string,array{string,string}> */
	public static function recovery_authorization_provider(): array {
		$cases = array();
		foreach ( array( 'plugin', 'theme' ) as $type ) {
			foreach ( array( 'capability', 'nonce', 'confirmation', 'allowed' ) as $boundary ) {
				$cases[ $type . '-' . $boundary ] = array( $type, $boundary );
			}
		}
		return $cases;
	}

	#[DataProvider( 'recovery_authorization_provider' )]
	public function test_recovery_authorization_controls_actual_management_removal( string $type, string $boundary ): void {
		$identifier = 'plugin' === $type ? 'example/example.php' : 'example';
		$token      = 'gh:repo-42:11111111-1111-4111-8111-111111111111';
		$record     = array(
			'package'        => $identifier,
			'adoption_token' => $token,
			'corrupt_policy' => 'invalid',
		);
		$original   = $record;
		$allowed    = 'allowed' === $boundary;
		$plugins    = $this->createMock( PluginRepository::class );
		$themes     = $this->createMock( ThemeRepository::class );
		$repository = 'plugin' === $type ? $plugins : $themes;
		$other      = 'plugin' === $type ? $themes : $plugins;
		$other->expects( self::never() )->method( 'recover_unlink' );
		$repository->expects( $allowed ? self::once() : self::never() )->method( 'recover_unlink' )
			->with( $identifier, $token, 'row', self::isCallable() )
			->willReturnCallback(
				static function ( string $target, string $lifetime, string $digest, callable $guard ) use ( &$record ): \RAN\Storage\PackageMutationResult {
					unset( $target, $lifetime, $digest );
					$guard();
					$record = null;
					return \RAN\Storage\PackageMutationResult::changed( \RAN\Storage\PackageStorageOperation::DELETE );
				}
			);
		$gateway = $this->createMock( \RAN\PackageRemoval\PackageRemovalGateway::class );
		$gateway->expects( $allowed ? self::once() : self::never() )->method( 'installed_fingerprint' )->with( $type, $identifier )->willReturn( 'files' );
		$gateway->expects( $allowed ? self::once() : self::never() )->method( 'invalidate_native_target' )->with( $type, $identifier );
		$lock = $this->createMock( WordPressUpdaterLock::class );
		$lock->expects( $allowed ? self::once() : self::never() )->method( 'acquire' )->willReturn( 'fixture-lock' );
		$lock->expects( $allowed ? self::once() : self::never() )->method( 'current_token' )->willReturn( 'fixture-lock' );
		$lock->expects( $allowed ? self::once() : self::never() )->method( 'release' )->with( 'fixture-lock' )->willReturn( true );
		$attempts   = new \RAN\Deployment\DeploymentAttemptRepository( new \RAN\Tests\Deployment\AttemptRepositoryDatabase(), 'wp_ran_booster_attempts', database_lifecycle: $this->createStub( \RAN\Storage\Database::class ) );
		$service    = new \RAN\PackageRemoval\PackageRemovalService( $plugins, $themes, $gateway, $attempts, $lock );
		$controller = new PackageAdminController( removals: $service );
		$dashboard  = $this->createMock( Dashboard::class );
		$dashboard->expects( in_array( $boundary, array( 'nonce', 'confirmation' ), true ) ? self::once() : self::never() )->method( 'add_failure_message' );
		$GLOBALS['ran_booster_test_capabilities'][ 'update_' . $type . 's' ] = 'capability' !== $boundary;
		$GLOBALS['ran_booster_test_nonce_valid']                             = 'nonce' !== $boundary;
		$request = array(
			'identifier'              => $identifier,
			'adoption_token'          => $token,
			'digest'                  => 'row',
			'installed_digest'        => 'files',
			'confirm_package_removal' => '1',
		);
		if ( 'confirmation' === $boundary ) {
			unset( $request['confirm_package_removal'] );
		}
		try {
			$result = $controller->manage( $dashboard, 'recover-' . $type, $request, true );
			if ( $allowed ) {
				self::assertIsString( $result );
				self::assertStringContainsString( 'connect=' . rawurlencode( $identifier ), $result );
				self::assertStringContainsString( 'ran_booster_package=' . rawurlencode( $identifier ), $result );
			} else {
				self::assertNotSame( 'capability', $boundary, 'Denied capabilities must terminate the request.' );
				self::assertFalse( $result );
			}
		} catch ( \RuntimeException ) {
			self::assertSame( 'capability', $boundary );
		}
		self::assertSame( $allowed ? null : $original, $record );
		self::assertSame( array( 'manage_options', 'update_' . $type . 's' ), $GLOBALS['ran_booster_test_capability_checks'] );
		self::assertSame( 'capability' === $boundary ? array() : array( PackageAdminController::recovery_action( $type, $identifier, $token, 'row', 'files' ) ), $GLOBALS['ran_booster_test_nonce_checks'] );
	}

	#[DataProvider( 'recovery_authorization_provider' )]
	public function test_unregistered_recovery_enforces_authorization_and_distinct_disk_state_redirects( string $type, string $boundary ): void {
		$identifier = 'plugin' === $type ? 'broken-plugin/broken-plugin.php' : 'broken-theme';
		$token      = 'gh:repo-42:11111111-1111-4111-8111-111111111111';
		$allowed    = 'allowed' === $boundary;
		foreach ( $allowed ? array( true, false ) : array( true ) as $folder_absent ) {
			$GLOBALS['ran_booster_test_capability_checks'] = array();
			$GLOBALS['ran_booster_test_nonce_checks']      = array();
			$plugins                                       = $this->createMock( PluginRepository::class );
			$themes                                        = $this->createMock( ThemeRepository::class );
			$repository                                    = 'plugin' === $type ? $plugins : $themes;
			$other = 'plugin' === $type ? $themes : $plugins;
			$other->expects( self::never() )->method( 'recover_unlink' );
			$repository->expects( $allowed ? self::once() : self::never() )->method( 'recover_unlink' )
				->with( $identifier, $token, 'row', self::isCallable() )
				->willReturnCallback(
					static function ( string $target, string $lifetime, string $digest, callable $guard ): \RAN\Storage\PackageMutationResult {
						unset( $target, $lifetime, $digest );
						$guard();
						return \RAN\Storage\PackageMutationResult::changed( \RAN\Storage\PackageStorageOperation::DELETE );
					}
				);
			$gateway = $this->createMock( \RAN\PackageRemoval\PackageRemovalGateway::class );
			$gateway->method( 'installed_targets' )->willReturn( array() );
			$gateway->expects( $allowed ? self::once() : self::never() )->method( 'deletion_postcondition' )
				->with( $type, $identifier, true )
				->willReturn( static fn (): bool => $folder_absent );
			$gateway->expects( $allowed ? self::once() : self::never() )->method( 'invalidate_native_target' )->with( $type, $identifier );
			$gateway->expects( self::never() )->method( 'delete_plugin' );
			$gateway->expects( self::never() )->method( 'delete_theme' );
			$lock = $this->createMock( WordPressUpdaterLock::class );
			$lock->expects( $allowed ? self::once() : self::never() )->method( 'acquire' )->willReturn( 'fixture-lock' );
			$lock->expects( $allowed ? self::once() : self::never() )->method( 'current_token' )->willReturn( 'fixture-lock' );
			$lock->expects( $allowed ? self::once() : self::never() )->method( 'release' )->with( 'fixture-lock' )->willReturn( true );
			$attempts   = new \RAN\Deployment\DeploymentAttemptRepository( new \RAN\Tests\Deployment\AttemptRepositoryDatabase(), 'wp_ran_booster_attempts', database_lifecycle: $this->createStub( \RAN\Storage\Database::class ) );
			$service    = new \RAN\PackageRemoval\PackageRemovalService( $plugins, $themes, $gateway, $attempts, $lock );
			$controller = new PackageAdminController( removals: $service );
			$dashboard  = $this->createMock( Dashboard::class );
			$dashboard->expects( in_array( $boundary, array( 'nonce', 'confirmation' ), true ) ? self::once() : self::never() )->method( 'add_failure_message' );
			$GLOBALS['ran_booster_test_capabilities'][ 'update_' . $type . 's' ] = 'capability' !== $boundary;
			$GLOBALS['ran_booster_test_nonce_valid']                             = 'nonce' !== $boundary;
			$request = array(
				'recovery_mode'           => 'unregistered',
				'identifier'              => $identifier,
				'adoption_token'          => $token,
				'digest'                  => 'row',
				'confirm_package_removal' => '1',
			);
			if ( 'confirmation' === $boundary ) {
				unset( $request['confirm_package_removal'] );
			}
			try {
				$result = $controller->manage( $dashboard, 'recover-' . $type, $request, true );
				if ( $allowed ) {
					self::assertIsString( $result );
					self::assertStringContainsString( 'page=ran-booster-' . $type . 's', $result );
					self::assertStringContainsString( 'ran_booster_result=' . ( $folder_absent ? 'unlink-absent' : 'unlink-on-disk' ), $result );
					self::assertStringContainsString( 'ran_booster_package=' . rawurlencode( $identifier ), $result );
					self::assertStringNotContainsString( 'connect=', $result );
				} else {
					self::assertNotSame( 'capability', $boundary );
					self::assertFalse( $result );
				}
			} catch ( \RuntimeException ) {
				self::assertSame( 'capability', $boundary );
			}
			self::assertSame( array( 'manage_options', 'update_' . $type . 's' ), $GLOBALS['ran_booster_test_capability_checks'] );
			self::assertSame(
				'capability' === $boundary ? array() : array( PackageAdminController::unregistered_recovery_action( $type, $identifier, $token, 'row' ) ),
				$GLOBALS['ran_booster_test_nonce_checks']
			);
			self::assertNotSame(
				PackageAdminController::recovery_action( $type, $identifier, $token, 'row', '' ),
				PackageAdminController::unregistered_recovery_action( $type, $identifier, $token, 'row' )
			);
		}
	}

	public function test_unhydrated_package_retains_generic_provider_failure_without_lookup(): void {
		$package              = new EditBoundaryPackage( 'fixture/fixture.php' );
		$plugins              = new EditBoundaryPluginRepository( $package );
		$themes               = new EditBoundaryThemeRepository( $package );
		$submitted            = new ExternalFixtureProvider( 'gh' );
		$providers            = new ProviderRegistry( array( $submitted ) );
		$_POST['ran_booster'] = array(
			'action'   => 'edit-plugin',
			'file'     => 'fixture/fixture.php',
			'provider' => 'gh',
		);
		$dashboard            = $this->createMock( Dashboard::class );
		$dashboard->expects( self::once() )->method( 'add_failure_message' )->with(
			self::callback(
				static fn ( mixed $message ): bool => $message instanceof WP_Error
				&& 'ran_booster_unavailable_package_provider' === $message->get_error_code()
				&& 'Booster could not verify the managed package Git provider. No changes were made.' === $message->get_error_message()
			),
			self::isInstanceOf( \TypeError::class )
		);
		$dashboard->expects( self::never() )->method( 'post_package_operation' );
		$this->dispatcher( $dashboard, $providers, $plugins, $themes )->dispatch_post_requests();
		self::assertSame( 0, $submitted->get_client()->get_requests() );
	}

	/**
	 * @return array<string, array{string, array<string, string>}>
	 */
	public static function unavailable_provider_edits(): array {
		return array(
			'plugin' => array(
				'edit-plugin',
				array(
					'file'       => 'fixture/fixture.php',
					'provider'   => 'gh',
					'repository' => 'owner/replacement',
				),
			),
			'theme'  => array(
				'edit-theme',
				array(
					'stylesheet' => 'fixture-theme',
					'provider'   => 'gh',
					'repository' => 'owner/replacement',
				),
			),
		);
	}

	/** @param array<string, string> $request */
	#[DataProvider( 'unavailable_provider_edits' )]
	public function test_unavailable_stored_provider_rejects_edit_before_resolving_the_submitted_provider(
		string $action,
		array $request
	): void {
		$identifier = reset( $request );
		self::assertIsString( $identifier );
		$package              = EditBoundaryPackage::make( $identifier, 'temporarily-offline' );
		$plugins              = new EditBoundaryPluginRepository( $package );
		$themes               = new EditBoundaryThemeRepository( $package );
		$submitted            = new ExternalFixtureProvider( 'gh' );
		$providers            = new ProviderRegistry( array( $submitted ) );
		$_POST['ran_booster'] = array_merge( array( 'action' => $action ), $request );

		$dashboard = $this->createMock( Dashboard::class );
		$dashboard->expects( self::once() )
			->method( 'add_failure_message' )
			->with(
				self::callback(
					static fn ( mixed $message ): bool => $message instanceof WP_Error
						&& 'ran_booster_unavailable_package_provider' === $message->get_error_code()
						&& array( 'feedback' => 'package_edit_failed' ) === $message->get_error_data()
				)
			);
		$dashboard->expects( self::never() )->method( 'post_package_operation' );

		$this->dispatcher( $dashboard, $providers, $plugins, $themes )->dispatch_post_requests();

		self::assertSame( 0, $submitted->get_client()->get_requests() );
		self::assertSame( 1, $plugins->lookups + $themes->lookups );
	}

	/** @return array<string, array{string, string, string}> */
	public static function unavailable_provider_disable_edits(): array {
		return array(
			'plugin' => array( 'edit-plugin', 'file', 'fixture/fixture.php' ),
			'theme'  => array( 'edit-theme', 'stylesheet', 'fixture-theme' ),
		);
	}

	#[DataProvider( 'unavailable_provider_disable_edits' )]
	public function test_unavailable_stored_provider_allows_turning_updates_off_without_provider_lookup(
		string $action,
		string $identifier_field,
		string $identifier
	): void {
		$GLOBALS['ran_booster_test_capabilities'] = array(
			'manage_options'   => true,
			'activate_plugins' => false,
		);
		$package                                  = EditBoundaryPackage::make( $identifier, 'temporarily-offline', true, 'deployment-profile' );
		$plugins                                  = new EditBoundaryPluginRepository( $package );
		$themes                                   = new EditBoundaryThemeRepository( $package );
		$submitted                                = new ExternalFixtureProvider( 'gh' );
		$providers                                = new ProviderRegistry( array( $submitted ) );
		$request                                  = array(
			'action'                 => $action,
			$identifier_field        => $identifier,
			'provider'               => 'temporarily-offline',
			'repository'             => 'owner/original',
			'credential_id'          => 'deployment-profile',
			'expected_credential_id' => 'deployment-profile',
			'branch'                 => 'main',
			'subdirectory'           => '',
			'deployment_policy'      => 'disabled',
		);

		$dashboard = $this->createMock( Dashboard::class );
		$dashboard->expects( self::never() )->method( 'add_failure_message' );
		$dashboard->expects( self::never() )->method( 'add_message' );
		$dashboard->expects( self::once() )
			->method( 'post_package_operation' )
			->with(
				$action,
				self::callback(
					static fn ( array $resolved ): bool => 'updates_disabled' === $resolved['repository_check_skipped']
						&& 'disabled' === $resolved['deployment_policy']
						&& 'temporarily-offline' === $resolved['provider']
						&& 'deployment-profile' === $resolved['credential_id']
				)
			)
			->willReturn( 'https://example.test/redirect' );

		$result = ( new PackageAdminController(
			repositories: new PackageRepositoryRequestResolver( $providers ),
			plugins: $plugins,
			themes: $themes,
			providers: $providers
		) )->manage( $dashboard, $action, $request, true );

		self::assertSame( 'https://example.test/redirect', $result );
		self::assertSame( 0, $submitted->get_client()->get_requests() );
		self::assertSame( 1, $plugins->lookups + $themes->lookups );
	}

	public function test_unavailable_stored_provider_rejects_disabled_edit_when_any_source_field_changes(): void {
		$package              = EditBoundaryPackage::make( 'fixture/fixture.php', 'temporarily-offline' );
		$plugins              = new EditBoundaryPluginRepository( $package );
		$themes               = new EditBoundaryThemeRepository( $package );
		$submitted            = new ExternalFixtureProvider( 'gh' );
		$providers            = new ProviderRegistry( array( $submitted ) );
		$_POST['ran_booster'] = array(
			'action'            => 'edit-plugin',
			'file'              => 'fixture/fixture.php',
			'provider'          => 'temporarily-offline',
			'repository'        => 'owner/original',
			'credential_id'     => '',
			'branch'            => 'changed-branch',
			'subdirectory'      => '',
			'deployment_policy' => 'disabled',
		);

		$dashboard = $this->createMock( Dashboard::class );
		$dashboard->expects( self::once() )
			->method( 'add_failure_message' )
			->with(
				self::callback(
					static fn ( mixed $message ): bool => $message instanceof WP_Error
						&& 'ran_booster_unavailable_package_provider' === $message->get_error_code()
						&& 'Only turning updates off is allowed until this package\'s stored Git provider is registered again.' === $message->get_error_message()
				)
			);
		$dashboard->expects( self::never() )->method( 'post_package_operation' );

		$this->dispatcher( $dashboard, $providers, $plugins, $themes )->dispatch_post_requests();

		self::assertSame( 0, $submitted->get_client()->get_requests() );
	}

	public function test_unlink_remains_available_when_the_stored_provider_is_unavailable(): void {
		$package              = EditBoundaryPackage::make( 'fixture/fixture.php', 'temporarily-offline' );
		$plugins              = new EditBoundaryPluginRepository( $package );
		$themes               = new EditBoundaryThemeRepository( $package );
		$providers            = new ProviderRegistry();
		$unlink_input         = array(
			'action' => 'unlink-plugin',
			'file'   => 'fixture/fixture.php',
		);
		$_POST['ran_booster'] = $unlink_input;

		$dashboard = $this->createMock( Dashboard::class );
		$dashboard->expects( self::never() )->method( 'add_message' );
		$dashboard->expects( self::once() )->method( 'post_package_operation' )->with( 'unlink-plugin', $unlink_input );

		$this->dispatcher( $dashboard, $providers, $plugins, $themes )->dispatch_post_requests();

		self::assertSame( 0, $plugins->lookups );
	}

	public function test_theme_unlink_remains_available_when_the_stored_provider_is_unavailable(): void {
		$package              = EditBoundaryPackage::make( 'fixture-theme', 'temporarily-offline' );
		$plugins              = new EditBoundaryPluginRepository( $package );
		$themes               = new EditBoundaryThemeRepository( $package );
		$providers            = new ProviderRegistry();
		$unlink_input         = array(
			'action'     => 'unlink-theme',
			'stylesheet' => 'fixture-theme',
		);
		$_POST['ran_booster'] = $unlink_input;

		$dashboard = $this->createMock( Dashboard::class );
		$dashboard->expects( self::never() )->method( 'add_message' );
		$dashboard->expects( self::once() )->method( 'post_package_operation' )->with( 'unlink-theme', $unlink_input );

		$this->dispatcher( $dashboard, $providers, $plugins, $themes )->dispatch_post_requests();

		self::assertSame( 0, $themes->lookups );
	}

	#[DataProvider( 'package_access' )]
	public function test_a_save_looks_the_repository_up_with_the_package_access( bool $is_private ): void {
		$package          = EditBoundaryPackage::make( 'fixture/fixture.php', 'gh', $is_private, 'deployment-profile' );
		$provider         = new CapturingPublicLookupProvider();
		$providers        = new ProviderRegistry( array( $provider ) );
		$lookup           = new InMemoryPublicRepositoryLookupProfileStore();
		$lookup->profiles = array( 'gh' => 'public-profile' );
		$request          = array(
			'action'                 => 'edit-plugin',
			'file'                   => 'fixture/fixture.php',
			'provider'               => 'gh',
			'repository'             => 'owner/original',
			'credential_id'          => 'deployment-profile',
			'expected_credential_id' => 'deployment-profile',
			'branch'                 => 'main',
			'deployment_policy'      => 'manual',
		);
		$dashboard        = $this->createMock( Dashboard::class );
		$dashboard->expects( self::once() )
			->method( 'post_package_operation' )
			->with(
				'edit-plugin',
				self::callback(
					static fn ( array $resolved ): bool => 'deployment-profile' === $resolved['credential_id']
						&& ! array_key_exists( 'public_lookup_profile_id', $resolved )
				)
			)
			->willReturn( 'https://example.test/redirect' );

		$result = ( new PackageAdminController(
			repositories: new PackageRepositoryRequestResolver( $providers ),
			plugins: new EditBoundaryPluginRepository( $package ),
			themes: new EditBoundaryThemeRepository( $package ),
			providers: $providers,
			public_lookup_profiles: $lookup
		) )->manage( $dashboard, 'edit-plugin', $request, true );

		self::assertSame( 'https://example.test/redirect', $result );
		self::assertCount( 1, $provider->requests );
		self::assertSame( 'deployment-profile', $provider->requests[0]->credential_id );
		self::assertFalse( $provider->requests[0]->public_only );
		self::assertCount( 1, $provider->archive_requests );
		self::assertSame( 'deployment-profile', $provider->archive_requests[0]->repository->credential_id );
	}

	/** @return array<string, array{bool}> */
	public static function package_access(): array {
		return array(
			'public package'  => array( false ),
			'private package' => array( true ),
		);
	}

	/** @return array<string, array{?string, ?string, bool, bool, string, ?string, bool}> */
	public static function public_package_save_lookups(): array {
		return array(
			'public branch with lookup profile'            => array( null, 'public-profile', true, true, 'branch', 'public-profile', true ),
			'public release with lookup profile'           => array( null, 'public-profile', true, true, 'release_asset', 'public-profile', true ),
			'package credential before lookup profile'     => array( 'deployment-profile', 'public-profile', true, true, 'branch', 'deployment-profile', false ),
			'package credential without secret authority'  => array( 'deployment-profile', 'public-profile', false, true, 'branch', 'deployment-profile', false ),
			'no secret authority falls back to anonymous'  => array( null, 'public-profile', false, true, 'branch', null, false ),
			'no lookup profile falls back to anonymous'    => array( null, null, true, true, 'branch', null, false ),
			'provider without default lookup is anonymous' => array( null, 'public-profile', true, false, 'branch', null, false ),
		);
	}

	#[DataProvider( 'public_package_save_lookups' )]
	public function test_a_public_package_save_follows_package_credential_then_lookup_profile_then_anonymous(
		?string $package_credential,
		?string $lookup_profile,
		bool $authority,
		bool $supports_default_profile,
		string $source,
		?string $expected_lookup_credential,
		bool $expected_public_only
	): void {
		$GLOBALS['ran_booster_test_capabilities'] = array(
			'manage_options'   => true,
			'activate_plugins' => $authority,
		);
		$package                                  = EditBoundaryPackage::make( 'fixture/fixture.php', 'gh', false, $package_credential );
		if ( 'release_asset' === $source ) {
			$package->set_source( \RAN\PackageSource::RELEASE_ASSET, 1 );
		}
		$provider         = new CapturingPublicLookupProvider( $supports_default_profile );
		$providers        = new ProviderRegistry( array( $provider ) );
		$lookup           = new InMemoryPublicRepositoryLookupProfileStore();
		$lookup->profiles = null === $lookup_profile ? array() : array( 'gh' => $lookup_profile );
		$request          = array_merge(
			$this->unchanged_edit_request(),
			null === $package_credential
				? array()
				: array(
					'credential_id'          => $package_credential,
					'expected_credential_id' => $package_credential,
				)
		);
		$dashboard        = $this->createMock( Dashboard::class );
		$dashboard->expects( self::once() )
			->method( 'post_package_operation' )
			->with(
				'edit-plugin',
				self::callback(
					static fn ( array $resolved ): bool => ( $package_credential ?? '' ) === $resolved['credential_id']
						&& '0' === $resolved['private']
						&& ! array_key_exists( 'public_lookup_profile_id', $resolved )
				)
			)
			->willReturn( 'https://example.test/redirect' );

		$result = ( new PackageAdminController(
			repositories: new PackageRepositoryRequestResolver( $providers ),
			plugins: new EditBoundaryPluginRepository( $package ),
			themes: new EditBoundaryThemeRepository( $package ),
			providers: $providers,
			public_lookup_profiles: $lookup
		) )->manage( $dashboard, 'edit-plugin', $request, true );

		self::assertSame( 'https://example.test/redirect', $result );
		self::assertCount( 1, $provider->requests );
		self::assertSame( $expected_lookup_credential, $provider->requests[0]->credential_id );
		self::assertSame( $expected_public_only, $provider->requests[0]->public_only );
		if ( 'branch' === $source ) {
			self::assertCount( 1, $provider->archive_requests );
			self::assertSame( $expected_lookup_credential, $provider->archive_requests[0]->repository->credential_id );
			self::assertFalse( $provider->archive_requests[0]->repository->private );
		} else {
			self::assertSame( array(), $provider->archive_requests );
		}
	}

	public function test_changing_the_branch_on_a_public_package_rechecks_with_the_saved_lookup_profile_and_checks_the_branch(): void {
		$package          = EditBoundaryPackage::make( 'fixture/fixture.php', 'gh' );
		$provider         = new CapturingPublicLookupProvider();
		$providers        = new ProviderRegistry( array( $provider ) );
		$lookup           = new InMemoryPublicRepositoryLookupProfileStore();
		$lookup->profiles = array( 'gh' => 'public-profile' );
		$confirmed_commit = str_repeat( 'a', 40 );
		$confirm_nonce    = wp_create_nonce(
			PackageAdminController::branch_switch_confirm_nonce_action(
				'plugin',
				'fixture/fixture.php',
				$package->get_source_revision(),
				'repository-id',
				'release/next',
				'',
				$confirmed_commit
			)
		);
		$request          = array_merge(
			$this->unchanged_edit_request(),
			array(
				'branch'                        => 'release/next',
				'confirm_branch_switch'         => '1',
				'confirmed_branch'              => 'release/next',
				'confirmed_commit'              => $confirmed_commit,
				'confirmed_subdirectory'        => '',
				'confirmed_branch_switch_nonce' => $confirm_nonce,
			)
		);
		$dashboard        = $this->createMock( Dashboard::class );
		$dashboard->expects( self::once() )
			->method( 'post_package_operation' )
			->with(
				'edit-plugin',
				self::callback(
					static fn ( array $resolved ): bool => 'release/next' === $resolved['branch']
						&& is_string( $resolved['selected_commit'] ?? null )
						&& hash_equals( $confirmed_commit, $resolved['selected_commit'] )
						&& '' === $resolved['credential_id']
						&& '0' === $resolved['private']
						&& ! array_key_exists( 'public_lookup_profile_id', $resolved )
						&& ! array_key_exists( 'repository_check_skipped', $resolved )
				)
			)
			->willReturn( 'https://example.test/redirect' );

		$result = ( new PackageAdminController(
			repositories: new PackageRepositoryRequestResolver( $providers ),
			plugins: new EditBoundaryPluginRepository( $package ),
			themes: new EditBoundaryThemeRepository( $package ),
			providers: $providers,
			public_lookup_profiles: $lookup
		) )->manage( $dashboard, 'edit-plugin', $request, true );

		self::assertSame( 'https://example.test/redirect', $result );
		self::assertCount( 1, $provider->requests );
		self::assertSame( 'public-profile', $provider->requests[0]->credential_id );
		self::assertTrue( $provider->requests[0]->public_only );
		self::assertCount( 1, $provider->archive_requests );
		self::assertSame( 'release/next', $provider->archive_requests[0]->ref );
		self::assertSame( 'public-profile', $provider->archive_requests[0]->repository->credential_id );
		self::assertFalse( $provider->archive_requests[0]->repository->private );
	}

	/** @return array<string, array{?string, ?\RAN\RepositoryProvider\ProviderFailure, string, bool, string}> */
	public static function rejected_save_credentials(): array {
		return array(
			'rejected package credential' => array( 'deployment-profile', null, 'deployment-profile', false, 'The Git provider rejected the selected credential.' ),
			'rejected lookup profile'     => array( null, new \RAN\RepositoryProvider\ProviderFailure( 'credential_rejected', 401 ), 'public-profile', true, 'The Git provider rejected the credential.' ),
		);
	}

	#[DataProvider( 'rejected_save_credentials' )]
	public function test_a_rejected_package_credential_or_lookup_profile_does_not_fall_through(
		?string $package_credential,
		?\RAN\RepositoryProvider\ProviderFailure $failure,
		string $expected_credential,
		bool $expected_public_only,
		string $expected_message
	): void {
		$package          = EditBoundaryPackage::make( 'fixture/fixture.php', 'gh', false, $package_credential );
		$provider         = new FailingLookupProvider( 401, $failure );
		$providers        = new ProviderRegistry( array( $provider ) );
		$lookup           = new InMemoryPublicRepositoryLookupProfileStore();
		$lookup->profiles = array( 'gh' => 'public-profile' );
		$request          = array_merge(
			$this->unchanged_edit_request(),
			null === $package_credential
				? array()
				: array(
					'credential_id'          => $package_credential,
					'expected_credential_id' => $package_credential,
				)
		);
		$dashboard        = $this->createMock( Dashboard::class );
		$dashboard->expects( self::once() )
			->method( 'add_failure_message' )
			->with(
				self::callback(
					static fn ( mixed $message ): bool => $message instanceof WP_Error
						&& $expected_message === $message->get_error_message()
				)
			);
		$dashboard->expects( self::never() )->method( 'post_package_operation' );

		$result = ( new PackageAdminController(
			repositories: new PackageRepositoryRequestResolver( $providers ),
			plugins: new EditBoundaryPluginRepository( $package ),
			themes: new EditBoundaryThemeRepository( $package ),
			providers: $providers,
			public_lookup_profiles: $lookup
		) )->manage( $dashboard, 'edit-plugin', $request, true );

		self::assertFalse( $result );
		self::assertSame( 1, $provider->lookups );
		self::assertSame( $expected_credential, $provider->requests[0]->credential_id );
		self::assertSame( $expected_public_only, $provider->requests[0]->public_only );
	}

	public function test_the_container_supplies_the_public_lookup_profile_store_to_the_package_admin_controller(): void {
		$container = new \RAN\Internal\CoreContainer();
		$container->bind( Dashboard::class, $this->createStub( Dashboard::class ) );
		$container->bind( ProviderRegistry::class, new ProviderRegistry() );
		$container->bind( SecretsFile::class, new SecretsFile( null, array() ) );
		foreach ( array(
			\RAN\Activity\ActivityStore::class,
			\RAN\Admin\BackgroundDeploymentFailureMonitor::class,
			\RAN\Admin\BulkPackageActionService::class,
			\RAN\Admin\Interaction\CoreAdminInteractionFacade::class,
			\RAN\Admin\ProviderTabLinks::class,
			\RAN\Deployment\DeploymentAttemptRepository::class,
			\RAN\Deployment\DeploymentCoordinator::class,
			\RAN\Logging\TemporaryDebugCapture::class,
			\RAN\PackageOperationService::class,
			\RAN\PackageRemoval\PackageRemovalService::class,
			\RAN\Secrets\SecretsStorageProvisioner::class,
			\RAN\Storage\CredentialUsageReader::class,
			\RAN\Storage\Database::class,
			WordPressUpdaterLock::class,
		) as $service ) {
			$container->bind( $service, ( new \ReflectionClass( $service ) )->newInstanceWithoutConstructor() );
		}

		$dispatcher = $container->make( Dispatcher::class );
		$controller = ( new \ReflectionProperty( Dispatcher::class, 'package_admin' ) )->getValue( $dispatcher );

		self::assertInstanceOf( PackageAdminController::class, $controller );
		self::assertInstanceOf(
			PublicRepositoryLookupProfileStore::class,
			( new \ReflectionProperty( PackageAdminController::class, 'public_lookup_profiles' ) )->getValue( $controller )
		);
	}

	public function test_invalid_subdirectory_names_the_field_before_provider_resolution(): void {
		$package   = EditBoundaryPackage::make( 'fixture/fixture.php', 'gh' );
		$plugins   = new EditBoundaryPluginRepository( $package );
		$themes    = new EditBoundaryThemeRepository( $package );
		$provider  = new CapturingPublicLookupProvider();
		$providers = new ProviderRegistry( array( $provider ) );
		$request   = array(
			'action'            => 'edit-plugin',
			'file'              => 'fixture/fixture.php',
			'provider'          => 'gh',
			'repository'        => 'owner/replacement',
			'credential_id'     => '',
			'branch'            => 'main',
			'subdirectory'      => '../fixture',
			'deployment_policy' => 'manual',
		);
		$dashboard = $this->createMock( Dashboard::class );
		$dashboard->expects( self::never() )->method( 'add_failure_message' );
		$dashboard->expects( self::never() )->method( 'post_package_operation' );

		$result = ( new PackageAdminController(
			repositories: new PackageRepositoryRequestResolver( $providers ),
			plugins: $plugins,
			themes: $themes,
			providers: $providers
		) )->manage( $dashboard, 'edit-plugin', $request, true );

		self::assertFalse( $result );
		self::assertSame( 400, $GLOBALS['ran_booster_test_status_header'] ?? null );
		self::assertSame(
			array(
				'subdirectory' => 'Enter a repository-relative subdirectory. Do not use a leading slash, empty path segments, or current-directory and parent-directory segments.',
			),
			PackageAdminController::take_form_field_errors( 'edit:plugin' )
		);
		self::assertCount( 0, $provider->requests );
	}

	public function test_a_public_package_saves_on_a_provider_without_a_default_public_lookup(): void {
		$package   = EditBoundaryPackage::make( 'fixture/fixture.php', 'gh', false, 'deployment-profile' );
		$providers = new ProviderRegistry( array( new CapturingPublicLookupProvider( false ) ) );
		$request   = array(
			'action'            => 'edit-plugin',
			'file'              => 'fixture/fixture.php',
			'provider'          => 'gh',
			'repository'        => 'owner/replacement',
			'credential_id'     => 'deployment-profile',
			'branch'            => 'main',
			'deployment_policy' => 'manual',
		);
		$dashboard = $this->createMock( Dashboard::class );
		$dashboard->expects( self::never() )->method( 'add_failure_message' );
		$dashboard->expects( self::once() )->method( 'post_package_operation' )->willReturn( 'https://example.test/redirect' );

		$result = ( new PackageAdminController( repositories: new PackageRepositoryRequestResolver( $providers ), plugins: new EditBoundaryPluginRepository( $package ), themes: new EditBoundaryThemeRepository( $package ), providers: $providers ) )->manage( $dashboard, 'edit-plugin', $request, true );

		self::assertSame( 'https://example.test/redirect', $result );
	}

	#[DataProvider( 'transient_lookup_failures' )]
	public function test_rate_limited_provider_does_not_block_saving_an_unchanged_repository( int $code ): void {
		$package   = EditBoundaryPackage::make( 'fixture/fixture.php', 'gh' );
		$provider  = new FailingLookupProvider( $code );
		$providers = new ProviderRegistry( array( $provider ) );
		$dashboard = $this->createMock( Dashboard::class );
		$dashboard->expects( self::never() )->method( 'add_failure_message' );
		$dashboard->expects( self::once() )
			->method( 'post_package_operation' )
			->with(
				'edit-plugin',
				self::callback(
					static fn ( array $resolved ): bool => ( 429 === $code ? 'rate_limited' : '1' ) === $resolved['repository_check_skipped']
						&& 'resolved' === $resolved['provider_repository_identity_source']
						&& 'repository-id' === $resolved['provider_repository_id']
						&& 'owner/original' === $resolved['repository']
				)
			)
			->willReturn( 'https://example.test/redirect' );

		$this->start_log_capture();
		try {
			$result = ( new PackageAdminController(
				repositories: new PackageRepositoryRequestResolver( $providers ),
				plugins: new EditBoundaryPluginRepository( $package ),
				themes: new EditBoundaryThemeRepository( $package ),
				providers: $providers
			) )->manage( $dashboard, 'edit-plugin', $this->unchanged_edit_request(), true );
			$lines  = $this->captured_log_lines();
		} finally {
			$this->stop_log_capture();
		}

		self::assertSame( 'https://example.test/redirect', $result );
		self::assertSame( 1, $provider->lookups, 'The provider is still asked first; only a failure falls back.' );
		self::assertSame( array( '[ran-booster] package repository check skipped {"event":"package_repository_check_skipped","operation":"edit-plugin","outcome_code":"http_' . $code . '","step":"package_repository_resolve"}' ), $lines );
	}

	/** @return array<string, array{int}> */
	public static function transient_lookup_failures(): array {
		return array(
			'rate limited'        => array( 429 ),
			'bad gateway'         => array( 502 ),
			'service unavailable' => array( 503 ),
			'gateway timeout'     => array( 504 ),
		);
	}

	/** @param array<string, string> $flag */
	#[DataProvider( 'saves_that_continue_to_the_provider' )]
	public function test_a_save_that_goes_on_to_use_the_provider_does_not_fall_back( array $flag, bool $is_private ): void {
		$package   = EditBoundaryPackage::make( 'fixture/fixture.php', 'gh', $is_private, $is_private ? 'deployment-profile' : null );
		$providers = new ProviderRegistry( array( new FailingLookupProvider( 429 ) ) );
		$request   = array_merge( $this->unchanged_edit_request(), $is_private ? array( 'credential_id' => 'deployment-profile' ) : array(), $flag );
		$dashboard = $this->createMock( Dashboard::class );
		$dashboard->expects( self::once() )->method( 'add_failure_message' );
		$dashboard->expects( self::never() )->method( 'post_package_operation' );

		$_POST['_ran_booster_reinstall_nonce'] = 'test-nonce'; // The reinstall form carries its own nonce field.
		$result                                = ( new PackageAdminController(
			repositories: new PackageRepositoryRequestResolver( $providers ),
			plugins: new EditBoundaryPluginRepository( $package ),
			themes: new EditBoundaryThemeRepository( $package ),
			providers: $providers
		) )->manage( $dashboard, 'edit-plugin', $request, true );

		unset( $_POST['_ran_booster_reinstall_nonce'] );

		self::assertFalse( $result );
	}

	/** @return array<string, array{array<string, string>, bool}> */
	public static function saves_that_continue_to_the_provider(): array {
		return array(
			'reinstall, public package'  => array( array( 'reinstall_after_save' => '1' ), false ),
			'reinstall, private package' => array( array( 'reinstall_after_save' => '1' ), true ),
		);
	}

	public function test_rate_limit_still_blocks_a_changed_repository_and_says_nothing_was_saved(): void {
		$package   = EditBoundaryPackage::make( 'fixture/fixture.php', 'gh' );
		$providers = new ProviderRegistry( array( new FailingLookupProvider( 429 ) ) );
		$dashboard = $this->createMock( Dashboard::class );
		$dashboard->expects( self::once() )
			->method( 'add_failure_message' )
			->with(
				self::callback(
					static fn ( mixed $message ): bool => $message instanceof WP_Error
						&& 'GitHub is limiting lookups from this site. Try again later. Nothing was saved.' === $message->get_error_message()
				)
			);
		$dashboard->expects( self::never() )->method( 'post_package_operation' );

		$result = ( new PackageAdminController(
			repositories: new PackageRepositoryRequestResolver( $providers ),
			plugins: new EditBoundaryPluginRepository( $package ),
			themes: new EditBoundaryThemeRepository( $package ),
			providers: $providers
		) )->manage( $dashboard, 'edit-plugin', array_merge( $this->unchanged_edit_request(), array( 'repository' => 'owner/replacement' ) ), true );

		self::assertFalse( $result );
	}

	public function test_a_carried_provider_failure_is_worded_by_core_when_a_changed_repository_is_blocked(): void {
		$package   = EditBoundaryPackage::make( 'fixture/fixture.php', 'gh' );
		$providers = new ProviderRegistry( array( new FailingLookupProvider( 0, new \RAN\RepositoryProvider\ProviderFailure( 'repository_identity_changed' ) ) ) );
		$dashboard = $this->createMock( Dashboard::class );
		$dashboard->expects( self::once() )
			->method( 'add_failure_message' )
			->with(
				self::callback(
					static fn ( mixed $message ): bool => $message instanceof WP_Error
						&& 'The repository changed identity. Review the package source.' === $message->get_error_message()
				),
				self::anything(),
				self::callback( static fn ( array $context ): bool => 'repository_identity_changed' === ( $context['reason'] ?? null ) )
			);
		$dashboard->expects( self::never() )->method( 'post_package_operation' );

		$result = ( new PackageAdminController(
			repositories: new PackageRepositoryRequestResolver( $providers ),
			plugins: new EditBoundaryPluginRepository( $package ),
			themes: new EditBoundaryThemeRepository( $package ),
			providers: $providers
		) )->manage( $dashboard, 'edit-plugin', array_merge( $this->unchanged_edit_request(), array( 'repository' => 'owner/replacement' ) ), true );

		self::assertFalse( $result );
	}

	#[\PHPUnit\Framework\Attributes\TestWith( array( 'rate_limited', 403 ) )]
	#[\PHPUnit\Framework\Attributes\TestWith( array( 'rate_limited_secondary', 403 ) )]
	#[\PHPUnit\Framework\Attributes\TestWith( array( 'rate_limited', null ) )]
	public function test_a_carried_rate_limit_still_lets_an_unchanged_settings_save_proceed( string $reason, ?int $status ): void {
		$package   = EditBoundaryPackage::make( 'fixture/fixture.php', 'gh' );
		$providers = new ProviderRegistry( array( new FailingLookupProvider( 0, new \RAN\RepositoryProvider\ProviderFailure( $reason, $status, retry_after: 60 ) ) ) );
		$dashboard = $this->createMock( Dashboard::class );
		$dashboard->expects( self::never() )->method( 'add_failure_message' );
		$dashboard->expects( self::once() )->method( 'post_package_operation' )->with( 'edit-plugin', self::callback( static fn ( array $resolved ): bool => 'rate_limited' === $resolved['repository_check_skipped'] ) )->willReturn( 'https://example.test/redirect' );

		$result = ( new PackageAdminController(
			repositories: new PackageRepositoryRequestResolver( $providers ),
			plugins: new EditBoundaryPluginRepository( $package ),
			themes: new EditBoundaryThemeRepository( $package ),
			providers: $providers
		) )->manage( $dashboard, 'edit-plugin', $this->unchanged_edit_request(), true );

		self::assertSame( 'https://example.test/redirect', $result );
	}

	public function test_a_carried_definitive_reason_blocks_even_with_a_transient_looking_status(): void {
		$package   = EditBoundaryPackage::make( 'fixture/fixture.php', 'gh' );
		$providers = new ProviderRegistry( array( new FailingLookupProvider( 0, new \RAN\RepositoryProvider\ProviderFailure( 'repository_not_found', 503 ) ) ) );
		$dashboard = $this->createMock( Dashboard::class );
		$dashboard->expects( self::once() )->method( 'add_failure_message' );
		$dashboard->expects( self::never() )->method( 'post_package_operation' );

		$result = ( new PackageAdminController(
			repositories: new PackageRepositoryRequestResolver( $providers ),
			plugins: new EditBoundaryPluginRepository( $package ),
			themes: new EditBoundaryThemeRepository( $package ),
			providers: $providers
		) )->manage( $dashboard, 'edit-plugin', $this->unchanged_edit_request(), true );

		self::assertFalse( $result );
	}

	#[DataProvider( 'definitive_lookup_failures' )]
	public function test_definitive_provider_answers_still_block_an_unchanged_repository( int $code ): void {
		$package   = EditBoundaryPackage::make( 'fixture/fixture.php', 'gh' );
		$providers = new ProviderRegistry( array( new FailingLookupProvider( $code ) ) );
		$dashboard = $this->createMock( Dashboard::class );
		$dashboard->expects( self::once() )->method( 'add_failure_message' );
		$dashboard->expects( self::never() )->method( 'post_package_operation' );

		$result = ( new PackageAdminController(
			repositories: new PackageRepositoryRequestResolver( $providers ),
			plugins: new EditBoundaryPluginRepository( $package ),
			themes: new EditBoundaryThemeRepository( $package ),
			providers: $providers
		) )->manage( $dashboard, 'edit-plugin', $this->unchanged_edit_request(), true );

		self::assertFalse( $result );
	}

	#[DataProvider( 'definitive_lookup_failures' )]
	public function test_a_provider_failure_notice_never_carries_the_provider_text( int $code ): void {
		$package   = EditBoundaryPackage::make( 'fixture/fixture.php', 'gh' );
		$providers = new ProviderRegistry( array( new FailingLookupProvider( $code, text: 'sntl-cred-7c1d https://signed.example.test/a.zip?token=sntl-cred-7c1d' ) ) );
		$dashboard = $this->createMock( Dashboard::class );
		$dashboard->expects( self::once() )
			->method( 'add_failure_message' )
			->with(
				self::callback( static fn ( \WP_Error $notice ): bool => ! str_contains( $notice->get_error_message() . print_r( $notice->get_error_data(), true ), 'sntl-cred' ) ), // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_print_r -- Flattens the notice data for the leak assertion.
				self::anything(),
				self::callback( static fn ( array $context ): bool => ! str_contains( implode( ' ', $context ), 'sntl-cred' ) )
			);

		( new PackageAdminController(
			repositories: new PackageRepositoryRequestResolver( $providers ),
			plugins: new EditBoundaryPluginRepository( $package ),
			themes: new EditBoundaryThemeRepository( $package ),
			providers: $providers
		) )->manage( $dashboard, 'edit-plugin', $this->unchanged_edit_request(), true );
	}

	/** @return array<string, array{int}> */
	public static function definitive_lookup_failures(): array {
		return array(
			'credential rejected' => array( 401 ),
			'access denied'       => array( 403 ),
			'not found'           => array( 404 ),
			'no code'             => array( 0 ),
		);
	}

	/** @return iterable<string, array{string, string, string}> */
	public static function coded_package_failures(): iterable {
		foreach ( array(
			'install-plugin'       => 'package_install_failed',
			'edit-theme'           => 'package_edit_failed',
			'update-plugin'        => 'package_update_failed',
			'unlink-theme'         => 'package_unlink_failed',
			'unlink-delete-plugin' => 'package_unlink_delete_failed',
		) as $action => $feedback ) {
			yield $action => array( $action, $feedback, 'manual' );
		}
		yield 'edit-plugin repository lookup' => array( 'edit-plugin', 'package_edit_failed', 'lookup' );
		yield 'install-theme mutation guard' => array( 'install-theme', 'package_install_failed', 'guard' );
		yield 'recover-plugin confirmation' => array( 'recover-plugin', 'package_recover_failed', 'recover' );
	}

	#[DataProvider( 'coded_package_failures' )]
	public function test_each_package_operation_failure_notice_carries_its_closed_feedback_key( string $action, string $feedback, string $path ): void {
		$dashboard = $this->message_dashboard();
		if ( 'manual' === $path ) {
			// Unconfigured operations fail every operation through the manual failure path.
			( new PackageAdminController() )->perform( $dashboard, $action, array(), array(), static fn ( \WP_Error|array $message ) => $dashboard->add_message( $message ) );
		} elseif ( 'lookup' === $path ) {
			$providers = new ProviderRegistry( array( new FailingLookupProvider( 404 ) ) );
			( new PackageAdminController(
				repositories: new PackageRepositoryRequestResolver( $providers ),
				plugins: new EditBoundaryPluginRepository( EditBoundaryPackage::make( 'fixture/fixture.php', 'gh' ) ),
				providers: $providers
			) )->manage( $dashboard, $action, $this->unchanged_edit_request(), true );
		} else {
			// Multisite refuses every package mutation; an incomplete recovery confirmation fails before its nonce.
			$GLOBALS['ran_booster_package_mutation_guard_multisite'] = 'guard' === $path;
			( new PackageAdminController() )->manage( $dashboard, $action, array( 'action' => $action ), true );
		}

		self::assertCount( 1, $dashboard->messages );
		self::assertSame( 'error', $dashboard->messages[0]['type'] );
		self::assertSame(
			match ( $path ) {
				'manual' => 'ran_booster_manual_action_failed',
				'lookup' => 'ran_booster_repository_error',
				'guard' => 'ran_booster_unsupported_package_operation',
				default => 'ran_booster_recovery_failed',
			},
			$dashboard->messages[0]['code']
		);
		self::assertSame( $feedback, $dashboard->messages[0]['feedback'] );
	}

	public function test_only_a_closed_feedback_key_in_error_data_reaches_the_notice(): void {
		$dashboard = $this->message_dashboard();
		$dashboard->add_message( new \WP_Error( 'ran_booster_example', 'Failed.', array( 'feedback' => 'Not a <key>' ) ) );
		$dashboard->add_message( new \WP_Error( 'ran_booster_example', 'Failed.', 'package_edit_failed' ) );

		self::assertArrayNotHasKey( 'feedback', $dashboard->messages[0] );
		self::assertArrayNotHasKey( 'feedback', $dashboard->messages[1] );
	}

	/** @return array<string, array{string, ?string, array<string, string>, bool}> */
	public static function package_credential_choices(): array {
		$own = array(
			'credential_id'          => ' deployment-profile ',
			'expected_credential_id' => 'deployment-profile',
		);
		return array(
			'install with a credential'             => array( 'install-plugin', null, array( 'credential_id' => 'deployment-profile' ), true ),
			'install a theme with a credential'     => array( 'install-theme', null, array( 'credential_id' => 'deployment-profile' ), true ),
			'install anonymously'                   => array( 'install-plugin', null, array(), false ),
			'edit to another credential'            => array( 'edit-plugin', 'deployment-profile', array( 'credential_id' => 'other-profile' ), true ),
			'edit a theme to another credential'    => array( 'edit-theme', 'deployment-profile', array( 'credential_id' => 'other-profile' ), true ),
			'edit a package without one to add one' => array( 'edit-plugin', null, array( 'credential_id' => 'deployment-profile' ), true ),
			'edit keeping its own credential'       => array( 'edit-plugin', 'deployment-profile', $own, false ),
			'save and reinstall keeping its own'    => array( 'edit-plugin', 'deployment-profile', $own + array( 'reinstall_after_save' => '1' ), false ),
			'edit clearing its credential'          => array( 'edit-plugin', 'deployment-profile', array(), false ),
		);
	}

	/** @param array<string, string> $choice */
	#[DataProvider( 'package_credential_choices' )]
	public function test_choosing_a_package_credential_needs_secret_authority( string $action, ?string $own, array $choice, bool $chooses ): void {
		$_POST['_ran_booster_reinstall_nonce']    = 'test-nonce'; // The reinstall form carries its own nonce field.
		$GLOBALS['ran_booster_test_capabilities'] = array( 'manage_options' => false );
		try {
			$this->manage_package_credential( $action, $own, $choice );
			self::fail( 'manage_options=false must deny package mutation before credential checks: ' . $action );
		} catch ( \RuntimeException $denied ) {
			self::assertStringContainsString( 'You do not have sufficient permissions', $denied->getMessage() );
		}
		foreach ( array( 'activate_plugins', null ) as $missing ) {
			$GLOBALS['ran_booster_test_capabilities']  = null === $missing ? array() : array( $missing => false );
			$GLOBALS['ran_booster_test_status_header'] = null;
			$case                                      = ( $missing ?? 'authorized' ) . ': ' . $action;
			[ $result, $lookups, $messages ]           = $this->manage_package_credential( $action, $own, $choice );
			$refused                                   = $chooses && null !== $missing;

			self::assertSame( $refused ? false : 'https://example.test/redirect', $result, $case );
			self::assertSame( $refused ? 0 : 1, $lookups, $case );
			self::assertSame( $refused ? 403 : null, $GLOBALS['ran_booster_test_status_header'], $case );
			$this->assert_credential_refusal( $refused, $action, $messages, $case );
		}
	}

	/** @return array<string, array{array<string, mixed>}> */
	public static function borrowed_own_credentials(): array {
		$own = array(
			'credential_id'          => 'deployment-profile',
			'expected_credential_id' => 'deployment-profile',
		);
		return array(
			'another provider'                => array( array( 'provider' => 'bb' ) + $own ),
			'another repository'              => array( array( 'repository' => 'owner/other-private' ) + $own ),
			'a cleared expected credential'   => array( array( 'expected_credential_id' => '' ) + $own ),
			'another expected credential'     => array( array( 'expected_credential_id' => 'other-profile' ) + $own ),
			'no expected credential'          => array( array( 'credential_id' => 'deployment-profile' ) ),
			'an expected credential not text' => array( array( 'expected_credential_id' => array( 'deployment-profile' ) ) + $own ),
		);
	}

	/**
	 * Its own credential is its own only for its own repository, and only while the locked save will
	 * still find it there.
	 *
	 * @param array<string, mixed> $borrowed
	 */
	#[DataProvider( 'borrowed_own_credentials' )]
	public function test_its_own_credential_is_never_borrowed_for_another_repository_or_a_changed_record( array $borrowed ): void {
		$GLOBALS['ran_booster_test_capabilities'] = array( 'activate_plugins' => false );
		[ $result, $lookups, $messages ]          = $this->manage_package_credential( 'edit-plugin', 'deployment-profile', $borrowed );

		self::assertFalse( $result );
		self::assertSame( 0, $lookups );
		$this->assert_credential_refusal( true, 'edit-plugin', $messages, 'borrowed' );
	}

	/**
	 * @param array<string, mixed> $choice
	 * @return array{string|bool, int, list<mixed>}
	 */
	private function manage_package_credential( string $action, ?string $own, array $choice ): array {
		$request   = array(
			'action'            => $action,
			'file'              => 'fixture/fixture.php',
			'stylesheet'        => 'fixture',
			'provider'          => 'gh',
			// An edit keeps its repository; a new install names one.
			'repository'        => str_starts_with( $action, 'edit-' ) ? 'owner/original' : 'owner/new',
			'credential_id'     => '',
			'branch'            => 'main',
			'deployment_policy' => 'manual',
		);
		$package   = EditBoundaryPackage::make( 'edit-theme' === $action ? 'fixture' : 'fixture/fixture.php', 'gh', false, $own );
		$provider  = new CapturingPublicLookupProvider();
		$providers = new ProviderRegistry( array( $provider ) );
		$dashboard = $this->createMock( Dashboard::class );
		$messages  = array();
		$dashboard->method( 'add_message' )->willReturnCallback(
			static function ( mixed $message ) use ( &$messages ): void {
				$messages[] = $message;
			}
		);
		$dashboard->method( 'post_package_operation' )->willReturn( 'https://example.test/redirect' );

		$result = ( new PackageAdminController( repositories: new PackageRepositoryRequestResolver( $providers ), plugins: new EditBoundaryPluginRepository( $package ), themes: new EditBoundaryThemeRepository( $package ), providers: $providers ) )->manage( $dashboard, $action, array_merge( $request, $choice ), true );

		return array( $result, count( $provider->requests ), $messages );
	}

	/** @param list<mixed> $messages */
	private function assert_credential_refusal( bool $refused, string $action, array $messages, string $label ): void {
		self::assertCount( $refused ? 1 : 0, $messages, $label );
		if ( $refused ) {
			self::assertInstanceOf( WP_Error::class, $messages[0] );
			self::assertSame( 'ran_booster_credential_authority_missing', $messages[0]->get_error_code() );
			self::assertSame( array( 'feedback' => str_starts_with( $action, 'install-' ) ? 'package_install_failed' : 'package_edit_failed' ), $messages[0]->get_error_data() );
		}
	}

	public function test_a_credential_authority_refusal_logs_only_its_code(): void {
		$GLOBALS['ran_booster_test_capabilities'] = array( 'activate_plugins' => false );
		$providers                                = new ProviderRegistry( array( new CapturingPublicLookupProvider() ) );
		$dashboard                                = $this->message_dashboard();
		$request                                  = array(
			'action'                              => 'install-plugin',
			'provider'                            => 'gh',
			'repository'                          => 'owner/secret-canary',
			'credential_id'                       => 'canary-profile',
			'public_lookup_profile_id'            => 'canary-lookup',
			'provider_repository_identity_source' => 'picker',
			'branch'                              => 'canary-branch',
			'deployment_policy'                   => 'manual',
		);

		$this->start_log_capture();
		try {
			$result = ( new PackageAdminController( repositories: new PackageRepositoryRequestResolver( $providers ), providers: $providers ) )->manage( $dashboard, 'install-plugin', $request, true );
			$lines  = $this->captured_log_lines();
		} finally {
			$this->stop_log_capture();
		}

		self::assertFalse( $result );
		self::assertSame( 'package_install_failed', $dashboard->messages[0]['feedback'] );
		self::assertSame( array( '[ran-booster] admin error notice emitted {"diagnostic_id":"ran_booster_credential_authority_missing","event":"admin_notice","source":"admin"}' ), $lines );
	}

	public function test_no_js_lookup_requires_manage_options_and_dispatches_to_wired_repository_picker(): void {
		$provider  = new CapturingPublicLookupProvider();
		$providers = new ProviderRegistry( array( $provider ) );
		$secrets   = $this->createStub( SecretsFile::class );
		$secrets->method( 'credential_profiles' )->willReturn( array() );
		$picker     = new \RAN\Admin\RepositoryPickerController(
			$providers,
			$secrets,
			new InMemoryPublicRepositoryLookupProfileStore()
		);
		$controller = new PackageAdminController(
			repositories: new PackageRepositoryRequestResolver( $providers ),
			providers: $providers,
			repository_picker: $picker
		);
		$dashboard  = $this->createMock( Dashboard::class );
		$dashboard->expects( self::never() )->method( 'post_package_operation' );

		// 1. A user with install_plugins but without manage_options is refused before any provider call.
		$GLOBALS['ran_booster_test_capabilities'] = array(
			'install_plugins' => true,
			'manage_options'  => false,
		);
		try {
			$controller->manage(
				$dashboard,
				'install-plugin',
				array(
					'action'     => 'install-plugin',
					'provider'   => 'gh',
					'repository' => 'owner/example',
					'lookup'     => '1',
				),
				true
			);
			self::fail( 'No-JS lookup must require manage_options.' );
		} catch ( \RuntimeException $denied ) {
			self::assertStringContainsString( 'You do not have sufficient permissions', $denied->getMessage() );
			self::assertSame( array(), $provider->requests );
		}

		// 2. An administrator with manage_options runs lookup and records the result for the view.
		$GLOBALS['ran_booster_test_capabilities'] = array(
			'install_plugins' => true,
			'manage_options'  => true,
		);
		$result                                   = $controller->manage(
			$dashboard,
			'install-plugin',
			array(
				'action'     => 'install-plugin',
				'provider'   => 'gh',
				'repository' => 'owner/example',
				'lookup'     => '1',
			),
			true
		);

		self::assertFalse( $result );
		self::assertCount( 1, $provider->requests );
		$recorded = \RAN\Admin\PackagePagePresenter::plugin()->take_install_lookup_result();
		self::assertIsArray( $recorded );
		self::assertTrue( $recorded['success'] );
		self::assertSame( 'lookup', $recorded['mode'] );
		self::assertSame( 'Repository found.', $recorded['data']['message'] ?? null );
	}

	public function test_no_js_owner_lookup_with_chosen_credential_dispatches_accessible_mode_with_owner(): void {
		$code     = ProviderCode::parse( 'gh' );
		$provider = new class( $code ) implements RepositoryProvider, CredentialedPublicRepositoryBrowser {

			use \RAN\Tests\RepositoryProvider\Support\SuppliesProviderDiagnostics;

			/** @var list<RepositoryBrowseRequest> */
			public array $browse_requests = array();

			public function __construct( private ProviderCode $code ) {
			}

			public function get_metadata(): ProviderMetadata {
				return new ProviderMetadata( $this->code, 'GitHub', 'https://github.com/', 'Owner' );
			}

			public function get_public_repository_browse_metadata(): PublicRepositoryBrowseMetadata {
				return new PublicRepositoryBrowseMetadata( true );
			}

			public function browse_repositories( RepositoryBrowseRequest $request ): RepositoryBrowseResult {
				$this->browse_requests[] = $request;
				if ( \RAN\RepositoryProvider\RepositoryBrowseMode::ACCESSIBLE === $request->get_mode() ) {
					return new RepositoryBrowseResult(
						array(
							new RepositoryDescriptor( $this->code, 'acme/private-plugin', 'private-plugin', '10', true, 'main', 'team_cred' ),
							new RepositoryDescriptor( $this->code, 'other/unrelated', 'unrelated', '11', true, 'main', 'team_cred' ),
						)
					);
				}

				return new RepositoryBrowseResult(
					array(
						new RepositoryDescriptor( $this->code, 'acme/public-plugin', 'public-plugin', '12', false, 'main', null ),
					)
				);
			}
		};

		$providers = new ProviderRegistry( array( $provider ) );
		$secrets   = $this->createStub( SecretsFile::class );
		$secrets->method( 'credential_profiles' )->willReturn(
			array(
				'team_cred' => array(
					'id'            => 'team_cred',
					'provider'      => 'gh',
					'label'         => 'Team key',
					'kind'          => 'fixture',
					'configuration' => array(),
					'source'        => 'file',
					'immutable'     => false,
					'configured'    => true,
					'self_destruct' => false,
					'destroy_on'    => null,
				),
			)
		);
		$picker     = new \RAN\Admin\RepositoryPickerController(
			$providers,
			$secrets,
			new InMemoryPublicRepositoryLookupProfileStore()
		);
		$controller = new PackageAdminController(
			repositories: new PackageRepositoryRequestResolver( $providers ),
			providers: $providers,
			repository_picker: $picker
		);
		$dashboard  = $this->createMock( Dashboard::class );
		$dashboard->expects( self::never() )->method( 'post_package_operation' );

		$GLOBALS['ran_booster_test_capabilities'] = array(
			'install_plugins'  => true,
			'manage_options'   => true,
			'activate_plugins' => true,
		);

		$result = $controller->manage(
			$dashboard,
			'install-plugin',
			array(
				'action'        => 'install-plugin',
				'provider'      => 'gh',
				'repository'    => 'acme',
				'credential_id' => 'team_cred',
				'lookup'        => '1',
			),
			true
		);

		self::assertFalse( $result );
		$recorded = \RAN\Admin\PackagePagePresenter::plugin()->take_install_lookup_result();
		self::assertIsArray( $recorded );
		self::assertTrue( $recorded['success'] );
		self::assertSame( 'accessible', $recorded['mode'] );
		self::assertCount( 2, $provider->browse_requests );
		self::assertSame( \RAN\RepositoryProvider\RepositoryBrowseMode::ACCESSIBLE, $provider->browse_requests[0]->get_mode() );
		self::assertSame( \RAN\RepositoryProvider\RepositoryBrowseMode::PUBLIC_OWNER, $provider->browse_requests[1]->get_mode() );
		self::assertSame( 'acme', $provider->browse_requests[1]->get_owner() );
		self::assertSame(
			array( 'acme/private-plugin', 'acme/public-plugin' ),
			array_column( $recorded['data']['repositories'] ?? array(), 'locator' )
		);

		// Without a chosen credential, owner lookup stays in public mode.
		$public_result = $controller->manage(
			$dashboard,
			'install-plugin',
			array(
				'action'     => 'install-plugin',
				'provider'   => 'gh',
				'repository' => 'acme',
				'lookup'     => '1',
			),
			true
		);

		self::assertFalse( $public_result );
		$public_recorded = \RAN\Admin\PackagePagePresenter::plugin()->take_install_lookup_result();
		self::assertIsArray( $public_recorded );
		self::assertTrue( $public_recorded['success'] );
		self::assertSame( 'public', $public_recorded['mode'] );
		self::assertCount( 3, $provider->browse_requests );
		self::assertSame( \RAN\RepositoryProvider\RepositoryBrowseMode::PUBLIC_OWNER, $provider->browse_requests[2]->get_mode() );
		self::assertNull( $provider->browse_requests[2]->get_credential_id() );

		// Trailing-slash owner input normalizes to owner browse in both accessible and public modes.
		$trailing_accessible = $controller->manage(
			$dashboard,
			'install-plugin',
			array(
				'action'        => 'install-plugin',
				'provider'      => 'gh',
				'repository'    => 'acme/',
				'credential_id' => 'team_cred',
				'lookup'        => '1',
			),
			true
		);
		self::assertFalse( $trailing_accessible );
		$trailing_accessible_recorded = \RAN\Admin\PackagePagePresenter::plugin()->take_install_lookup_result();
		self::assertIsArray( $trailing_accessible_recorded );
		self::assertTrue( $trailing_accessible_recorded['success'] );
		self::assertSame( 'accessible', $trailing_accessible_recorded['mode'] );
		self::assertSame( 'acme', $provider->browse_requests[4]->get_owner() );

		$trailing_public = $controller->manage(
			$dashboard,
			'install-plugin',
			array(
				'action'     => 'install-plugin',
				'provider'   => 'gh',
				'repository' => 'acme/',
				'lookup'     => '1',
			),
			true
		);
		self::assertFalse( $trailing_public );
		$trailing_public_recorded = \RAN\Admin\PackagePagePresenter::plugin()->take_install_lookup_result();
		self::assertIsArray( $trailing_public_recorded );
		self::assertTrue( $trailing_public_recorded['success'] );
		self::assertSame( 'public', $trailing_public_recorded['mode'] );
		self::assertSame( 'acme', $provider->browse_requests[5]->get_owner() );

		// Malformed slash inputs are still routed to lookup and rejected with invalid_repository_format.
		foreach ( array( '/', '/repo', 'acme//', 'a/b/c', 'acme/repo/', './', '../', 'bad owner/' ) as $malformed ) {
			$invalid_result = $controller->manage(
				$dashboard,
				'install-plugin',
				array(
					'action'     => 'install-plugin',
					'provider'   => 'gh',
					'repository' => $malformed,
					'lookup'     => '1',
				),
				true
			);
			self::assertFalse( $invalid_result, $malformed );
			$invalid_recorded = \RAN\Admin\PackagePagePresenter::plugin()->take_install_lookup_result();
			self::assertIsArray( $invalid_recorded, $malformed );
			self::assertFalse( $invalid_recorded['success'], $malformed );
			self::assertSame( 'lookup', $invalid_recorded['mode'], $malformed );
			self::assertSame( 400, $invalid_recorded['status'], $malformed );
			self::assertSame( 'invalid_repository_format', $invalid_recorded['data']['reason'] ?? null, $malformed );
			self::assertSame( 'Enter a repository in owner/repo format.', $invalid_recorded['data']['message'] ?? null, $malformed );
		}
		self::assertCount( 6, $provider->browse_requests, 'Malformed inputs must never trigger a browse call.' );
	}

	private function message_dashboard(): Dashboard {
		return new class() extends Dashboard {
			public function __construct() {}
		};
	}

	#[\PHPUnit\Framework\Attributes\TestWith( array( '1' ) )]
	#[\PHPUnit\Framework\Attributes\TestWith( array( 'rate_limited' ) )]
	#[\PHPUnit\Framework\Attributes\TestWith( array( 'updates_disabled' ) )]
	public function test_a_browser_supplied_skipped_check_marker_is_discarded( string $marker ): void {
		$package   = EditBoundaryPackage::make( 'fixture/fixture.php', 'gh' );
		$provider  = new CapturingPublicLookupProvider();
		$providers = new ProviderRegistry( array( $provider ) );
		$dashboard = $this->createMock( Dashboard::class );
		$dashboard->expects( self::once() )
			->method( 'post_package_operation' )
			->with(
				'edit-plugin',
				self::callback( static fn ( array $resolved ): bool => ! array_key_exists( 'repository_check_skipped', $resolved ) )
			)
			->willReturn( 'https://example.test/redirect' );

		( new PackageAdminController(
			repositories: new PackageRepositoryRequestResolver( $providers ),
			plugins: new EditBoundaryPluginRepository( $package ),
			themes: new EditBoundaryThemeRepository( $package ),
			providers: $providers
		) )->manage( $dashboard, 'edit-plugin', array_merge( $this->unchanged_edit_request(), array( 'repository_check_skipped' => $marker ) ), true );
	}

	public function test_scoped_package_edit_htmx_redirect_emits_hx_location_without_pushing_history(): void {
		$package   = EditBoundaryPackage::make( 'fixture/fixture.php', 'gh' );
		$providers = new ProviderRegistry( array( new CapturingPublicLookupProvider() ) );
		$dashboard = $this->createStub( Dashboard::class );
		$dashboard->method( 'post_package_operation' )->willReturn( 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&action=edit&package=fixture%2Ffixture.php&saved=1' );

		$dispatcher = new class(
			$dashboard,
			$providers,
			new SecretsFile( null, array() ),
			new ManagedPackageWebhookAuthorityResolver( new EditBoundaryPluginRepository( $package ), new EditBoundaryThemeRepository( $package ) ),
			new PackageAdminController(
				repositories: new PackageRepositoryRequestResolver( $providers ),
				plugins: new EditBoundaryPluginRepository( $package ),
				themes: new EditBoundaryThemeRepository( $package ),
				providers: $providers
			),
			$this->createStub( WordPressUpdaterLock::class )
		) extends Dispatcher {
			public ?string $captured_url      = null;
			public ?string $captured_location = null;

			protected function redirect_to( string $url ): never {
				$this->captured_url      = $url;
				$this->captured_location = $this->htmx_location_header( $url );
				throw new \RuntimeException( 'captured-redirect' );
			}
		};

		$previous_server = $_SERVER;
		try {
			$edit_request               = $this->unchanged_edit_request();
			$_POST['_wpnonce']          = wp_create_nonce( PackageAdminController::package_nonce_action( 'edit-plugin', $edit_request['file'] ) );
			$_POST['ran_booster']       = $edit_request;
			$_SERVER['REQUEST_METHOD']  = 'POST';
			$_SERVER['HTTP_HX_REQUEST'] = 'true';
			$_SERVER['HTTP_HX_TARGET']  = 'ran-booster-package-edit-region';

			try {
				$dispatcher->dispatch_post_requests();
				self::fail( 'Expected scoped package save to redirect.' );
			} catch ( \RuntimeException $exception ) {
				self::assertSame( 'captured-redirect', $exception->getMessage() );
			}

			self::assertIsString( $dispatcher->captured_location );
			$scoped = json_decode( $dispatcher->captured_location, true );
			self::assertSame(
				array(
					'path'   => '/wp-admin/admin.php?page=ran-booster-plugins&action=edit&package=fixture%2Ffixture.php&saved=1',
					'target' => '#ran-booster-package-edit-region',
					'select' => '#ran-booster-package-edit-region',
					'swap'   => 'outerHTML show:none',
					'push'   => 'false',
				),
				$scoped
			);

			unset( $_SERVER['HTTP_HX_TARGET'] );
			try {
				$dispatcher->dispatch_post_requests();
				self::fail( 'Expected full-page HTMX redirect.' );
			} catch ( \RuntimeException $exception ) {
				self::assertSame( 'captured-redirect', $exception->getMessage() );
			}

			self::assertIsString( $dispatcher->captured_location );
			$full = json_decode( $dispatcher->captured_location, true );
			self::assertSame(
				array(
					'path'   => '/wp-admin/admin.php?page=ran-booster-plugins&action=edit&package=fixture%2Ffixture.php&saved=1',
					'target' => '#wpbody-content',
					'select' => '#wpbody-content',
					'swap'   => 'outerHTML show:none',
				),
				$full
			);

			unset( $_SERVER['HTTP_HX_REQUEST'] );
			try {
				$dispatcher->dispatch_post_requests();
				self::fail( 'Expected native redirect.' );
			} catch ( \RuntimeException $exception ) {
				self::assertSame( 'captured-redirect', $exception->getMessage() );
			}

			self::assertNull( $dispatcher->captured_location );
		} finally {
			unset( $_POST['ran_booster'] );
			$_SERVER = $previous_server;
		}
	}

	public function test_htmx_package_mutation_expired_nonce_names_expired_session_while_capability_failure_keeps_denial(): void {
		$controller = new PackageAdminController();
		$dashboard  = $this->createMock( Dashboard::class );
		$dashboard->expects( self::never() )->method( 'post_package_operation' );

		$previous_server = $_SERVER;
		try {
			$_SERVER['REQUEST_METHOD']                = 'POST';
			$_SERVER['HTTP_HX_REQUEST']               = 'true';
			$_POST['_wpnonce']                        = 'expired-nonce';
			$GLOBALS['ran_booster_test_nonce_checks'] = array();
			$GLOBALS['ran_booster_test_capabilities'] = array();

			$captured = null;
			try {
				\RAN\Admin\Component\NonceField::with_htmx_expired_responder(
					static function ( string $message, ?string $region ) use ( &$captured ): never {
						$captured = array( $message, $region );
						throw new \RuntimeException( 'PACKAGE_EXPIRED_INTERCEPTED' );
					},
					fn (): bool|string => $controller->manage( $dashboard, 'edit-plugin', $this->unchanged_edit_request(), true )
				);
				self::fail( 'An expired HTMX package mutation must terminate via the shared expired-session responder.' );
			} catch ( \RuntimeException $intercepted ) {
				self::assertSame( 'PACKAGE_EXPIRED_INTERCEPTED', $intercepted->getMessage() );
			}
			self::assertSame(
				array( 'Your session expired. Reload the page and try again.', 'ran-booster-package-mutation-error' ),
				$captured
			);
			self::assertSame( array(), $GLOBALS['ran_booster_test_nonce_checks'] );

			// Without JavaScript (no HTTP_HX_REQUEST), check_admin_referer() preserves native behaviour.
			unset( $_SERVER['HTTP_HX_REQUEST'] );
			$GLOBALS['ran_booster_test_nonce_valid'] = false;
			try {
				$controller->manage( $dashboard, 'edit-plugin', $this->unchanged_edit_request(), true );
				self::fail( 'A non-HTMX invalid nonce must still fail in check_admin_referer().' );
			} catch ( \RuntimeException $native_failure ) {
				self::assertSame( 'Invalid nonce.', $native_failure->getMessage() );
			}
			self::assertSame(
				array( PackageAdminController::package_nonce_action( 'edit-plugin', $this->unchanged_edit_request()['file'] ) ),
				$GLOBALS['ran_booster_test_nonce_checks']
			);

			// A capability failure over HTMX keeps its permission denial and never shows the expired-session message.
			$_SERVER['HTTP_HX_REQUEST']               = 'true';
			$GLOBALS['ran_booster_test_nonce_valid']  = true;
			$GLOBALS['ran_booster_test_capabilities'] = array( 'update_plugins' => false );
			try {
				$controller->manage( $dashboard, 'edit-plugin', $this->unchanged_edit_request(), true );
				self::fail( 'A capability failure must terminate before nonce verification.' );
			} catch ( \RuntimeException $denied ) {
				self::assertSame( 'You do not have sufficient permissions to access this page.', $denied->getMessage() );
			}
		} finally {
			$_SERVER = $previous_server;
			unset( $_POST['_wpnonce'], $GLOBALS['ran_booster_test_capabilities'] );
			$GLOBALS['ran_booster_test_nonce_valid'] = true;
		}
	}

	public function test_manage_recover_and_manage_bulk_reject_missing_manage_options_capability(): void {
		$controller = new PackageAdminController();
		$dashboard  = $this->createMock( Dashboard::class );
		$dashboard->expects( self::never() )->method( 'post_package_operation' );
		$dashboard->expects( self::never() )->method( 'bulk_package_redirect' );

		$GLOBALS['ran_booster_test_capabilities'] = array(
			'manage_options'     => false,
			'install_plugins'    => true,
			'install_themes'     => true,
			'update_plugins'     => true,
			'update_themes'      => true,
			'delete_plugins'     => true,
			'delete_themes'      => true,
			'activate_plugins'   => true,
			'deactivate_plugins' => true,
		);

		$manage_actions = array(
			'install-plugin',
			'install-theme',
			'edit-plugin',
			'edit-theme',
			'update-plugin',
			'update-theme',
			'unlink-plugin',
			'unlink-theme',
			'unlink-delete-plugin',
			'unlink-delete-theme',
			'recover-plugin',
			'recover-theme',
		);
		foreach ( $manage_actions as $action ) {
			$GLOBALS['ran_booster_test_nonce_checks'] = array();
			try {
				$controller->manage( $dashboard, $action, array( 'action' => $action ), true );
				self::fail( 'Expected manage_options denial for action: ' . $action );
			} catch ( \RuntimeException $denied ) {
				self::assertStringContainsString( 'You do not have sufficient permissions', $denied->getMessage(), $action );
				self::assertSame( array(), $GLOBALS['ran_booster_test_nonce_checks'], $action );
			}
		}

		foreach ( array( 'bulk-plugin', 'bulk-theme' ) as $bulk_action ) {
			$GLOBALS['ran_booster_test_nonce_checks'] = array();
			try {
				$controller->manage_bulk(
					$dashboard,
					$bulk_action,
					array(
						'bulk_action' => \RAN\Admin\BulkPackageAction::QUEUE_UPDATE,
						'identifiers' => array( 'example/example.php' ),
					),
					true
				);
				self::fail( 'Expected manage_options denial for bulk action: ' . $bulk_action );
			} catch ( \RuntimeException $denied ) {
				self::assertStringContainsString( 'You do not have sufficient permissions', $denied->getMessage(), $bulk_action );
				self::assertSame( array(), $GLOBALS['ran_booster_test_nonce_checks'], $bulk_action );
			}
		}
	}

	public function test_package_post_error_paths_emit_non_200_http_status_headers(): void {
		$dashboard = $this->createMock( Dashboard::class );
		$dashboard->expects( self::never() )->method( 'post_package_operation' );

		// 1. PackageMutationGuard refusal -> 403.
		$GLOBALS['ran_booster_package_mutation_guard_multisite'] = true;
		$GLOBALS['ran_booster_test_status_header']               = null;
		try {
			$controller = new PackageAdminController();
			self::assertFalse( $controller->manage( $dashboard, 'install-plugin', array( 'action' => 'install-plugin' ), true ) );
			self::assertSame( 403, $GLOBALS['ran_booster_test_status_header'] );
		} finally {
			unset( $GLOBALS['ran_booster_package_mutation_guard_multisite'] );
		}

		// 2. Credential authority missing -> 403.
		$GLOBALS['ran_booster_test_capabilities']  = array(
			'manage_options'   => true,
			'activate_plugins' => false,
		);
		$GLOBALS['ran_booster_test_status_header'] = null;
		$providers                                 = new ProviderRegistry( array( new ExternalFixtureProvider( 'gh' ) ) );
		$controller                                = new PackageAdminController(
			repositories: new PackageRepositoryRequestResolver( $providers ),
			providers: $providers
		);
		self::assertFalse(
			$controller->manage(
				$dashboard,
				'install-plugin',
				array(
					'action'        => 'install-plugin',
					'provider'      => 'gh',
					'repository'    => 'owner/repo',
					'credential_id' => 'saved-profile',
				),
				true
			)
		);
		self::assertSame( 403, $GLOBALS['ran_booster_test_status_header'] );

		// 3. Recovery failures (missing fields and missing confirmation checkbox) -> 400.
		$GLOBALS['ran_booster_test_capabilities']  = array();
		$GLOBALS['ran_booster_test_status_header'] = null;
		self::assertFalse( $controller->manage( $dashboard, 'recover-plugin', array(), true ) );
		self::assertSame( 400, $GLOBALS['ran_booster_test_status_header'] );

		$GLOBALS['ran_booster_test_status_header'] = null;
		self::assertFalse(
			$controller->manage(
				$dashboard,
				'recover-plugin',
				array(
					'identifier'       => 'example/example.php',
					'adoption_token'   => 'gh:1:11111111-1111-4111-8111-111111111111',
					'digest'           => 'row',
					'installed_digest' => 'files',
				),
				true
			)
		);
		self::assertSame( 400, $GLOBALS['ran_booster_test_status_header'] );

		// 4. Stored package with unavailable provider -> 409.
		$package                                   = EditBoundaryPackage::make( 'fixture/fixture.php', 'temporarily-offline' );
		$edit_controller                           = new PackageAdminController(
			repositories: new PackageRepositoryRequestResolver( $providers ),
			plugins: new EditBoundaryPluginRepository( $package ),
			themes: new EditBoundaryThemeRepository( $package ),
			providers: $providers
		);
		$GLOBALS['ran_booster_test_status_header'] = null;
		self::assertFalse(
			$edit_controller->manage(
				$dashboard,
				'edit-plugin',
				array(
					'action'            => 'edit-plugin',
					'file'              => 'fixture/fixture.php',
					'provider'          => 'gh',
					'repository'        => 'owner/original',
					'deployment_policy' => 'manual',
				),
				true
			)
		);
		self::assertSame( 409, $GLOBALS['ran_booster_test_status_header'] );

		// 5. Repository resolution failure (unknown provider) -> 400.
		$GLOBALS['ran_booster_test_status_header'] = null;
		self::assertFalse(
			$controller->manage(
				$dashboard,
				'install-plugin',
				array(
					'action'     => 'install-plugin',
					'provider'   => 'missing-provider',
					'repository' => 'owner/repo',
				),
				true
			)
		);
		self::assertSame( 400, $GLOBALS['ran_booster_test_status_header'] );
	}

	/** @return array<string, mixed> */
	private function unchanged_edit_request(): array {
		return array(
			'action'            => 'edit-plugin',
			'file'              => 'fixture/fixture.php',
			'provider'          => 'gh',
			'repository'        => 'owner/original',
			'credential_id'     => '',
			'branch'            => 'main',
			'subdirectory'      => '',
			'deployment_policy' => 'manual',
		);
	}

	private function dispatcher(
		Dashboard $dashboard,
		ProviderRegistry $providers,
		PluginRepository $plugins,
		ThemeRepository $themes
	): Dispatcher {
		return new Dispatcher(
			$dashboard,
			$providers,
			new SecretsFile( null, array() ),
			new ManagedPackageWebhookAuthorityResolver( $plugins, $themes ),
			new PackageAdminController( repositories: new PackageRepositoryRequestResolver( $providers ), plugins: $plugins, themes: $themes, providers: $providers ),
			$this->createStub( WordPressUpdaterLock::class )
		);
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Focused dispatcher fixtures stay beside their tests.
final class EditBoundaryPackage extends AbstractPackage {

	public function __construct( private readonly string $identifier = '' ) {
	}

	public static function make( string $identifier, string $provider, bool $is_private = false, ?string $credential_id = null ): self {
		$package = new self( $identifier );
		$package->set_repository( new ManagedRepository( $provider, 'owner/original', 'repository-id', 'main', $is_private, $credential_id ) );

		return $package;
	}

	public function get_identifier(): string {
		return $this->identifier;
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Focused dispatcher fixtures stay beside their tests.
final class EditBoundaryPluginRepository extends PluginRepository {

	public int $lookups = 0;

	public function __construct( private readonly Package $package ) {
	}

	/** @return Package */
	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- The fixture implementation of booster_plugin_from_file retains the production method contract; these inputs do not affect this controlled result.
	public function booster_plugin_from_file( $file ) {
		++$this->lookups;

		return $this->package;
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Focused dispatcher fixtures stay beside their tests.
final class EditBoundaryThemeRepository extends ThemeRepository {

	public int $lookups = 0;

	public function __construct( private readonly Package $package ) {
	}

	/** @return Package */
	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- The fixture implementation of booster_theme_from_stylesheet retains the production method contract; these inputs do not affect this controlled result.
	public function booster_theme_from_stylesheet( $stylesheet ) {
		++$this->lookups;

		return $this->package;
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Focused dispatcher fixtures stay beside their tests.
final class CapturingPublicLookupProvider implements RepositoryProvider, CredentialedPublicRepositoryBrowser {

	use \RAN\Tests\RepositoryProvider\Support\SuppliesProviderDiagnostics;

	/** @var list<RepositoryLookupRequest> */
	public array $requests = array();

	/** @var list<\RAN\RepositoryProvider\ArchiveRequest> */
	public array $archive_requests = array();

	public function __construct( private readonly bool $supports_default_public_profile = true ) {
	}

	public function get_metadata(): ProviderMetadata {
		return new ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub', 'https://example.test/', 'Owner', archive_api_version: 2 );
	}

	public function get_public_repository_browse_metadata(): PublicRepositoryBrowseMetadata {
		return new PublicRepositoryBrowseMetadata( $this->supports_default_public_profile );
	}

	public function browse_repositories( RepositoryBrowseRequest $request ): RepositoryBrowseResult {
		unset( $request );
		return new RepositoryBrowseResult( array() );
	}

	public function resolve_repository( RepositoryLookupRequest $request ): RepositoryDescriptor {
		$this->requests[] = $request;

		return new RepositoryDescriptor(
			ProviderCode::parse( 'gh' ),
			$request->locator,
			'replacement',
			'repository-id',
			false,
			'main',
			$request->credential_id
		);
	}

	public function prepare_archive( \RAN\RepositoryProvider\ArchiveRequest $request ): \RAN\RepositoryProvider\PreparedArchive {
		$this->archive_requests[] = $request;
		return new \RAN\Tests\RepositoryProvider\Support\ExternalFixturePreparedArchive( 'https://example.test/unused.zip', str_repeat( 'a', 40 ) );
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Focused dispatcher fixtures stay beside their tests.
final class FailingLookupProvider implements RepositoryProvider, CredentialedPublicRepositoryBrowser {

	use \RAN\Tests\RepositoryProvider\Support\SuppliesProviderDiagnostics;

	public int $lookups = 0;

	/** @var list<RepositoryLookupRequest> */
	public array $requests = array();

	public function __construct( private readonly int $code, private readonly ?\RAN\RepositoryProvider\ProviderFailure $failure = null, private readonly bool $after_lookup = false, private readonly string $text = 'Provider lookup failed.' ) {
	}

	public function get_metadata(): ProviderMetadata {
		return new ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub', 'https://example.test/', 'Owner', archive_api_version: 2 );
	}

	public function get_public_repository_browse_metadata(): PublicRepositoryBrowseMetadata {
		return new PublicRepositoryBrowseMetadata( true );
	}

	public function browse_repositories( RepositoryBrowseRequest $request ): RepositoryBrowseResult {
		unset( $request );
		return new RepositoryBrowseResult( array() );
	}

	public function resolve_repository( RepositoryLookupRequest $request ): RepositoryDescriptor {
		$this->requests[] = $request;
		++$this->lookups;
		if ( $this->after_lookup ) {
			return new RepositoryDescriptor( ProviderCode::parse( 'gh' ), 'owner/original', 'fixture', 'repository-id', false, 'main', null );
		}

		throw null === $this->failure
			? new \RuntimeException( $this->text, $this->code )
			: new \RAN\RepositoryProvider\ProviderRequestFailed( $this->failure );
	}

	public function prepare_archive( \RAN\RepositoryProvider\ArchiveRequest $request ): \RAN\RepositoryProvider\PreparedArchive {
		unset( $request );
		throw null === $this->failure ? new \RuntimeException( $this->text, $this->code ) : new \RAN\RepositoryProvider\ProviderRequestFailed( $this->failure );
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Focused dispatcher fixtures stay beside their tests.
final class CapturingRepositoryProvider implements RepositoryProvider {

	use \RAN\Tests\RepositoryProvider\Support\SuppliesProviderDiagnostics;

	/** @var list<RepositoryLookupRequest> */
	public array $requests = array();

	public function get_metadata(): ProviderMetadata {
		return new ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub', 'https://example.test/', 'Owner', archive_api_version: 2 );
	}

	public function resolve_repository( RepositoryLookupRequest $request ): RepositoryDescriptor {
		$this->requests[] = $request;

		return new RepositoryDescriptor(
			ProviderCode::parse( 'gh' ),
			$request->locator,
			'replacement',
			'repository-id',
			true,
			'main',
			$request->credential_id
		);
	}

	public function prepare_archive( \RAN\RepositoryProvider\ArchiveRequest $request ): \RAN\RepositoryProvider\PreparedArchive {
		unset( $request );
		throw new \RuntimeException( 'Archive preparation is not used by this test.' );
	}
}
