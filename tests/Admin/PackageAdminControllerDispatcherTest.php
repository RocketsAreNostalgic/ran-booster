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
require_once dirname( __DIR__ ) . '/Support/NonceFieldHttpFunctions.php';

use PHPUnit\Framework\{AssertionFailedError, TestCase};
use PHPUnit\Framework\Attributes\{DataProvider, PreserveGlobalState, RunInSeparateProcess, TestWith};
use PHPUnit\Framework\MockObject\MockObject;
use RAN\{AbstractPackage, Booster, Dashboard, Dispatcher, ManagedRepository, Package, PackageOperationService, PackageRepositoryRequestResolver, PackageSource};
use RAN\Activity\ActivityStore;
use RAN\Admin\{AdminTabRegistry, BulkPackageAction, BulkPackageResult, DeploymentAdminPresenter, ManagedPackageWebhookAuthorityResolver, PackageAdminController, PackagePagePresenter, ProviderSettingsPresenter, ProviderTabLinks, RepositoryPickerController};
use RAN\Deployment\{DeploymentAttemptRepository, DeploymentCheckFailure, DeploymentCoordinator};
use RAN\Internal\CoreContainer;
use RAN\Logging\TemporaryDebugCapture;
use RAN\PackageRemoval\{PackageRemovalGateway, PackageRemovalService};
use RAN\RepositoryProvider\{ArchiveRequest, PreparedArchive, ProviderCode, ProviderFailure, ProviderMetadata, ProviderRegistry, ProviderRequestFailed, PublicRepositoryBrowseMetadata, RepositoryBrowseMode, RepositoryBrowseRequest, RepositoryBrowseResult, RepositoryBrowser, RepositoryDescriptor, RepositoryLookupRequest, RepositoryProvider};
use RAN\Secrets\{SecretsFile, SecretsStorageProvisioner};
use RAN\Settings\PublicRepositoryLookupProfileStore;
use RAN\Storage\{CredentialUsageReader, Database, PackageMutationResult, PackageStorageOperation, PluginRepository, ThemeRepository};
use RAN\Tests\Activity\ActivityConnection;
use RAN\Tests\Deployment\AttemptRepositoryDatabase;
use RAN\Tests\RepositoryProvider\Support\{ExternalFixturePreparedArchive, ExternalFixtureProvider, SuppliesProviderDiagnostics};
use RAN\Tests\Support\{BuildsStubDashboard, CapturesBoosterLog, HtmxResponseCapture, InMemoryPublicRepositoryLookupProfileStore};
use RAN\Troubleshooting\{LocalTroubleshootingService, TroubleshootingService};
use RAN\WordPress\WordPressUpdaterLock;
use WP_Error;

require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

final class PackageAdminControllerDispatcherTest extends TestCase {

	use BuildsStubDashboard;
	use CapturesBoosterLog;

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
		unset(
			$_SERVER['REQUEST_METHOD'],
			$GLOBALS['ran_booster_package_mutation_guard_multisite'],
			$GLOBALS['ran_booster_test_capability_checks'],
			$GLOBALS['ran_booster_test_nonce_checks'],
			$GLOBALS['ran_booster_test_capabilities'],
			$GLOBALS['ran_booster_test_nonce_valid']
		);
	}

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
		$provider  = new FailingLookupProvider( 503, new ProviderFailure( $reason, 503 ), $after_lookup );
		$expected  = 'ref_not_found' === $reason
			? 'The selected branch could not be found. Check the branch name on the provider.'
			: 'The Git provider redirected the request somewhere that is not allowed.';
		$dashboard = $this->expecting_failure_dashboard(
			static fn ( mixed $message ): bool => $message instanceof WP_Error && $expected === $message->get_error_message()
		);

		self::assertFalse( $this->edit_controller( $provider, $package )->manage( $dashboard, 'edit-' . $type, $this->unchanged_edit_request() + array( 'stylesheet' => 'fixture' ), true ) );
	}

	/** @return array<string, array{FailingLookupProvider, array<string, string>, ?string, ?string}> */
	public static function blocked_edit_saves(): array {
		return array(
			'transient branch failure on changed branch' => array( new FailingLookupProvider( 0, new ProviderFailure( 'rate_limited', retry_after: 60 ), true ), array( 'branch' => 'renamed' ), null, null ),
			'rate limit with empty branch'               => array( new FailingLookupProvider( 429 ), array( 'branch' => '' ), 'GitHub is limiting lookups from this site. Try again later. Nothing was saved.', null ),
			'rate limit on changed repository'           => array( new FailingLookupProvider( 429 ), array( 'repository' => 'owner/replacement' ), 'GitHub is limiting lookups from this site. Try again later. Nothing was saved.', null ),
			'carried identity change on changed repo'    => array( new FailingLookupProvider( 0, new ProviderFailure( 'repository_identity_changed' ) ), array( 'repository' => 'owner/replacement' ), 'The repository changed identity. Review the package source.', 'repository_identity_changed' ),
			'definitive reason with transient status'    => array( new FailingLookupProvider( 0, new ProviderFailure( 'repository_not_found', 503 ) ), array(), null, null ),
			'definitive 401 on unchanged repository'     => array( new FailingLookupProvider( 401 ), array(), null, null ),
			'definitive 403 on unchanged repository'     => array( new FailingLookupProvider( 403 ), array(), null, null ),
			'definitive 404 on unchanged repository'     => array( new FailingLookupProvider( 404 ), array(), null, null ),
			'definitive 0 on unchanged repository'       => array( new FailingLookupProvider( 0 ), array(), null, null ),
		);
	}

	/** @param array<string, string> $overrides */
	#[DataProvider( 'blocked_edit_saves' )]
	public function test_blocked_provider_lookup_answers_refuse_saving_the_package( FailingLookupProvider $provider, array $overrides, ?string $expected_message, ?string $expected_reason ): void {
		$package   = EditBoundaryPackage::make( 'fixture/fixture.php', 'gh' );
		$dashboard = $this->expecting_failure_dashboard(
			null === $expected_message ? null : static fn ( mixed $message ): bool => $message instanceof WP_Error && $expected_message === $message->get_error_message(),
			null === $expected_reason ? null : static fn ( array $context ): bool => isset( $context['reason'] ) && $expected_reason === $context['reason']
		);

		self::assertFalse( $this->edit_controller( $provider, $package )->manage( $dashboard, 'edit-plugin', $this->unchanged_edit_request( $overrides ), true ) );
	}

	public function test_a_release_managed_package_saves_without_branch_verification(): void {
		$package = EditBoundaryPackage::make( 'fixture/fixture.php', 'gh' );
		$package->set_source( PackageSource::RELEASE_ASSET, 1 );
		$provider = new FailingLookupProvider( 404, new ProviderFailure( 'ref_not_found', 404 ), true );

		self::assertSame( 'https://example.test/redirect', $this->edit_controller( $provider, $package )->manage( $this->expecting_save_dashboard(), 'edit-plugin', $this->unchanged_edit_request(), true ) );
	}

	#[TestWith( array( 'plugin' ) )]
	#[TestWith( array( 'theme' ) )]
	public function test_release_managed_credential_edit_refuses_a_definite_failure_for_plugins_and_themes( string $type ): void {
		$package = EditBoundaryPackage::make( 'plugin' === $type ? 'fixture/fixture.php' : 'fixture', 'gh', true, 'old-profile' );
		$package->set_source( PackageSource::RELEASE_ASSET, 2 );
		$provider = new FailingLookupProvider( 401 );
		$request  = $this->unchanged_edit_request(
			array(
				'action'                 => 'edit-' . $type,
				'stylesheet'             => 'fixture',
				'credential_id'          => 'new-rejected-profile',
				'expected_credential_id' => 'old-profile',
			)
		);

		self::assertFalse( $this->edit_controller( $provider, $package )->manage( $this->expecting_failure_dashboard(), 'edit-' . $type, $request, true ), $type );
		self::assertSame( 1, $provider->lookups, $type );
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
			$package->set_source( PackageSource::RELEASE_ASSET, 1 );
		}
		$provider  = new FailingLookupProvider( $code, null === $reason ? null : new ProviderFailure( $reason, $code ), 'ref_not_found' === $reason );
		$dashboard = $this->expecting_save_dashboard(
			'edit-' . $type,
			static fn ( array $resolved ): bool => 'updates_disabled' === $resolved['repository_check_skipped']
				&& 'disabled' === $resolved['deployment_policy']
				&& 'repository-id' === $resolved['provider_repository_id']
				&& 'main' === $resolved['branch']
		);
		$request   = $this->unchanged_edit_request(
			array(
				'action'            => 'edit-' . $type,
				'stylesheet'        => 'fixture',
				'deployment_policy' => 'disabled',
			)
		);

		[ $result, $lines ] = $this->capture_logs(
			fn (): bool|string => $this->edit_controller( $provider, $package )->manage( $dashboard, 'edit-' . $type, $request, true )
		);

		self::assertSame( 'https://example.test/redirect', $result );
		self::assertSame( 0, $provider->lookups, 'A deleted branch or rejected credential cannot block choosing Disabled.' );
		self::assertSame( array( '[ran-booster] package repository check skipped {"event":"package_repository_check_skipped","operation":"edit-' . $type . '","outcome_code":"updates_disabled","step":"package_repository_resolve"}' ), $lines );
	}

	/** @return array<string, array{array<string, string>, bool}> */
	public static function saves_that_still_check(): array {
		return array(
			'Disabled, changed repository'      => array( array( 'repository' => 'owner/other' ), true ),
			'Disabled, changed credential'      => array( array( 'credential_id' => 'other-profile' ), true ),
			'Disabled, changed subfolder'       => array( array( 'subdirectory' => 'packages/fixture' ), true ),
			'Disabled, reinstall requested'     => array( array( 'reinstall_after_save' => '1' ), true ),
			'Disabled, empty branch (private)'  => array( array( 'branch' => '' ), true ),
			'Disabled, empty branch (public)'   => array( array( 'branch' => '' ), false ),
			'Disabled, empty branch, reinstall' => array(
				array(
					'branch'               => '',
					'reinstall_after_save' => '1',
				),
				true,
			),
			'Manual, unchanged'                 => array( array( 'deployment_policy' => 'manual' ), true ),
		);
	}

	public function test_a_changed_branch_on_a_disabled_save_refuses_before_asking_the_provider(): void {
		$package   = EditBoundaryPackage::make( 'fixture/fixture.php', 'gh', true, 'deployment-profile' );
		$provider  = new FailingLookupProvider( 401 );
		$captured  = null;
		$dashboard = $this->createMock( Dashboard::class );
		$dashboard->expects( self::once() )
			->method( 'add_message' )
			->with(
				self::callback(
					static function ( mixed $message ) use ( &$captured ): bool {
						$captured = $message;
						return $message instanceof WP_Error;
					}
				)
			);
		$dashboard->expects( self::never() )->method( 'add_failure_message' );
		$dashboard->expects( self::never() )->method( 'post_package_operation' );
		$request = $this->unchanged_edit_request(
			array(
				'branch'            => 'renamed',
				'credential_id'     => 'deployment-profile',
				'deployment_policy' => 'disabled',
			)
		);

		self::assertFalse( $this->edit_controller( $provider, $package )->manage( $dashboard, 'edit-plugin', $request, true ) );
		self::assertSame( 0, $provider->lookups, 'An explicit branch change under Disabled refuses before asking the provider.' );
		self::assertInstanceOf( WP_Error::class, $captured );
		self::assertSame( 'ran_booster_branch_change_updates_disabled', $captured->get_error_code() );
		self::assertStringContainsString( 'Updates are set to Disabled', $captured->get_error_message() );
	}

	/** @param array<string, string> $change */
	#[DataProvider( 'saves_that_still_check' )]
	public function test_a_changed_source_or_another_policy_still_checks_the_provider_and_logs_no_skipped_check( array $change, bool $is_private ): void {
		$package  = EditBoundaryPackage::make( 'fixture/fixture.php', 'gh', $is_private, $is_private ? 'deployment-profile' : null );
		$provider = new FailingLookupProvider( 401 );
		$request  = $this->unchanged_edit_request(
			array_merge(
				array(
					'credential_id'     => $is_private ? 'deployment-profile' : '',
					'deployment_policy' => 'disabled',
				),
				$change
			)
		);

		$_POST['_ran_booster_reinstall_nonce'] = 'test-nonce'; // The reinstall form carries its own nonce field.
		try {
			[ $result, $lines ] = $this->capture_logs(
				fn (): bool|string => $this->edit_controller( $provider, $package )->manage( $this->expecting_failure_dashboard(), 'edit-plugin', $request, true )
			);
		} finally {
			unset( $_POST['_ran_booster_reinstall_nonce'] );
		}

		self::assertFalse( $result );
		self::assertSame( 1, $provider->lookups );
		self::assertSame( array(), array_values( array_filter( $lines, static fn ( string $line ): bool => str_contains( $line, 'package_repository_check_skipped' ) ) ), 'The skipped-check line is written only when the provider was not asked.' );
	}

	public function test_manual_working_copy_copy_requires_one_exact_core_activity_record(): void {
		$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
		$db                                      = new ActivityConnection();
		$correlation                             = str_repeat( 'a', 32 );
		$row                                     = array(
			'correlation'  => $correlation,
			'provenance'   => 'core',
			'operation'    => 'update',
			'subject_type' => 'plugin',
			'status'       => 'failed',
			'reason'       => 'policy_blocked',
			'facts'        => wp_json_encode(
				array(
					'branch_refusal'                 => 'target_is_working_copy',
					'deployment_attempt_id'          => 17,
					'deployment_source'              => 'manual',
					'deployment_state'               => 'failed',
					'deployment_outcome'             => 'policy_blocked',
					'deployment_mutation_started_at' => null,
				)
			),
		);
		$presenter                               = new DeploymentAdminPresenter( activity_store: new ActivityStore( $db ) );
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
		$fallbacks = array( array(), array( $row, $row ) );
		foreach ( array(
			'provenance'  => 'provider',
			'operation'   => 'install',
			'status'      => 'succeeded',
			'correlation' => str_repeat( 'b', 32 ),
			'facts'       => '{}',
		) as $field => $bad_value ) {
			$fallbacks[] = array( array_replace( $row, array( $field => $bad_value ) ) );
		}
		foreach ( $fallbacks as $rows ) {
			$db->read_results = array( $rows );
			$fallback         = $presenter->deployment_failure( 'policy_blocked', $correlation, 'update-plugin' );
			self::assertStringContainsString( 'A package update policy blocked', $fallback['message']['message'] ?? '' );
		}
	}

	#[TestWith( array( true, 'Updates are paused by a <a href="https://example.test/wp-admin/admin.php?page=ran-booster-settings#ran-booster-general-branch_sources">site setting</a>. No files were changed.' ), 'administrator with settings link' )]
	#[TestWith( array( false, 'Updates are paused by a site setting. No files were changed.' ), 'user without manage_options stays plain' )]
	public function test_a_paused_refusal_formats_the_setting_link_by_capability_and_logs_only_its_code( bool $can_manage_options, string $expected_message ): void {
		if ( ! $can_manage_options ) {
			$GLOBALS['ran_booster_test_capabilities'] = array( 'manage_options' => false );
		}
		$captured = $this->perform_coded_refusal( 'update-plugin', 'source_paused' );

		self::assertIsArray( $captured[0] );
		self::assertSame( 'warning', $captured[0]['type'] ?? null );
		self::assertSame( 'ran_booster_refused_source_paused', $captured[0]['code'] ?? null );
		self::assertSame( $expected_message, $captured[0]['message'] ?? null );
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

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_a_paused_refusal_links_the_setting_on_the_network_admin_on_multisite(): void {
		$GLOBALS['ran_booster_dashboard_test_multisite'] = true;
		$captured                                        = $this->perform_coded_refusal( 'update-plugin', 'source_paused' );

		self::assertIsArray( $captured[0] );
		self::assertSame( 'warning', $captured[0]['type'] ?? null );
		self::assertStringContainsString( '<a href="https://example.test/wp-admin/network/admin.php?page=ran-booster-settings#ran-booster-general-branch_sources">site setting</a>', (string) ( $captured[0]['message'] ?? '' ) );
	}

	public function test_a_paused_refusal_renders_with_warning_intent_and_never_error_intent(): void {
		foreach ( array( 'update-plugin', 'update-theme', 'edit-plugin' ) as $action ) {
			$captured = $this->perform_coded_refusal( $action, 'source_paused' );
			self::assertIsArray( $captured[0], $action );
			self::assertSame( 'warning', $captured[0]['type'] ?? null, $action );

			$html = $this->render_notices( array( $captured[0] ) );

			foreach ( array( 'notice-warning', 'is-warning', 'data-ran-booster-ui-notice-intent="warning"', 'role="status"' ) as $present ) {
				self::assertStringContainsString( $present, $html, $action );
			}
			foreach ( array( 'notice-error', 'is-error', 'data-ran-booster-ui-notice-intent="error"', 'role="alert"' ) as $absent ) {
				self::assertStringNotContainsString( $absent, $html, $action );
			}
		}
	}

	public function test_a_refused_bulk_action_names_the_refusing_lock_owner_on_its_signed_result_page(): void {
		$previous_database = $GLOBALS['wpdb'] ?? null;
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- The real updater lock reads its row through this isolated fake.
		$GLOBALS['wpdb'] = new AttemptRepositoryDatabase();
		$_POST           = array();
		WordPressUpdaterLock::take_refusal();
		try {
			$token = ( new WordPressUpdaterLock() )->acquire();
			self::assertTrue( ( new WordPressUpdaterLock() )->is_occupied() );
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
		$captured = $this->perform_coded_refusal( 'install-plugin', 'provider_failed' );

		self::assertInstanceOf( WP_Error::class, $captured[0] );
		self::assertSame( 'ran_booster_refused_provider_failed', $captured[0]->get_error_code() );
		self::assertSame(
			array(
				'operation'    => 'install-plugin',
				'outcome_code' => 'provider_failed',
				'step'         => 'manual_package_operation',
			),
			$captured[1]
		);

		$html = $this->render_notices(
			array(
				array(
					'type'    => 'error',
					'code'    => $captured[0]->get_error_code(),
					'message' => $captured[0]->get_error_message(),
				),
			)
		);

		self::assertSame( 1, substr_count( $html, 'panel=logging">Troubleshooting logging</a>' ) );
		self::assertStringNotContainsString( '&lt;a', $html );
	}

	public function test_return_context_is_bounded_and_belongs_to_the_current_package_type(): void {
		$plugins     = new EditBoundaryPluginRepository( EditBoundaryPackage::make( 'fixture/fixture.php', 'gh' ) );
		$themes      = new EditBoundaryThemeRepository( EditBoundaryPackage::make( 'fixture', 'gh' ) );
		$deployments = $this->createStub( DeploymentCoordinator::class );
		$deployments->method( 'execute_manual' )->willReturn(
			array(
				'status'         => 'succeeded',
				'correlation_id' => str_repeat( 'a', 32 ),
				'outcome_code'   => 'succeeded',
			)
		);
		$secrets   = new SecretsFile( null, array() );
		$registry  = new ProviderRegistry();
		$dashboard = new Dashboard(
			new Database(),
			$plugins,
			new Booster(),
			$themes,
			new ProviderSettingsPresenter( $registry, $secrets, new CredentialUsageReader() ),
			new TroubleshootingService( new LocalTroubleshootingService( $secrets ), $registry ),
			package_operations: $this->package_operation_service( $deployments, $plugins, $themes )
		);

		$extract = static function ( string $type ) use ( $dashboard ): array {
			$url = $dashboard->post_package_operation(
				'update-' . $type,
				array(
					'plugin' === $type ? 'file' : 'stylesheet' => 'plugin' === $type ? 'fixture/fixture.php' : 'fixture',
					'repository' => 'owner/original',
				)
			);
			self::assertIsString( $url );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Extracts redirect query parameters produced by Dashboard::post_package_operation().
			parse_str( (string) parse_url( $url, PHP_URL_QUERY ), $query );
			$context = array();
			foreach ( $query as $key => $value ) {
				if ( is_string( $key ) && str_starts_with( $key, 'return_' ) && 'return_type' !== $key ) {
					$context[ substr( $key, 7 ) ] = $value;
				}
			}

			return $context;
		};

		try {
			$_GET = array(
				'package'         => 'fixture/fixture.php',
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
				$extract( 'plugin' )
			);
			self::assertSame( array(), $extract( 'theme' ) );
			$_GET['return_source'] = array( 'branch' );
			$_GET['return_policy'] = 'invalid';
			$_GET['return_s']      = array( 'invalid' );
			self::assertSame( array( 'provider' => 'gh' ), $extract( 'plugin' ) );
		} finally {
			$_GET = array();
		}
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
		$gateway    = $this->createMock( PackageRemovalGateway::class );
		$gateway->expects( $allowed ? self::once() : self::never() )->method( 'installed_fingerprint' )->with( $type, $identifier )->willReturn( 'files' );
		$gateway->expects( $allowed ? self::once() : self::never() )->method( 'invalidate_native_target' )->with( $type, $identifier );
		$result = $this->run_recovery_boundary(
			$type,
			$boundary,
			$identifier,
			$token,
			$gateway,
			array(
				'identifier'              => $identifier,
				'adoption_token'          => $token,
				'digest'                  => 'row',
				'installed_digest'        => 'files',
				'confirm_package_removal' => '1',
			),
			PackageAdminController::recovery_action( $type, $identifier, $token, 'row', 'files' ),
			static function () use ( &$record ): void {
				$record = null;
			}
		);
		if ( $allowed ) {
			self::assertIsString( $result );
			self::assertStringContainsString( 'connect=' . rawurlencode( $identifier ), $result );
			self::assertStringContainsString( 'ran_booster_package=' . rawurlencode( $identifier ), $result );
		}
		self::assertSame( $allowed ? null : $original, $record );
	}

	#[DataProvider( 'recovery_authorization_provider' )]
	public function test_unregistered_recovery_enforces_authorization_and_distinct_disk_state_redirects( string $type, string $boundary ): void {
		$identifier = 'plugin' === $type ? 'broken-plugin/broken-plugin.php' : 'broken-theme';
		$token      = 'gh:repo-42:11111111-1111-4111-8111-111111111111';
		$allowed    = 'allowed' === $boundary;
		foreach ( $allowed ? array( true, false ) : array( true ) as $folder_absent ) {
			$gateway = $this->createMock( PackageRemovalGateway::class );
			$gateway->method( 'installed_targets' )->willReturn( array() );
			$gateway->expects( $allowed ? self::once() : self::never() )->method( 'deletion_postcondition' )
				->with( $type, $identifier, true )
				->willReturn( static fn (): bool => $folder_absent );
			$gateway->expects( $allowed ? self::once() : self::never() )->method( 'invalidate_native_target' )->with( $type, $identifier );
			$gateway->expects( self::never() )->method( 'delete_plugin' );
			$gateway->expects( self::never() )->method( 'delete_theme' );
			$result = $this->run_recovery_boundary(
				$type,
				$boundary,
				$identifier,
				$token,
				$gateway,
				array(
					'recovery_mode'           => 'unregistered',
					'identifier'              => $identifier,
					'adoption_token'          => $token,
					'digest'                  => 'row',
					'confirm_package_removal' => '1',
				),
				PackageAdminController::unregistered_recovery_action( $type, $identifier, $token, 'row' )
			);
			if ( $allowed ) {
				self::assertIsString( $result );
				self::assertStringContainsString( 'page=ran-booster-' . $type . 's', $result );
				self::assertStringContainsString( 'ran_booster_result=' . ( $folder_absent ? 'unlink-absent' : 'unlink-on-disk' ), $result );
				self::assertStringContainsString( 'ran_booster_package=' . rawurlencode( $identifier ), $result );
				self::assertStringNotContainsString( 'connect=', $result );
			}
			self::assertNotSame(
				PackageAdminController::recovery_action( $type, $identifier, $token, 'row', '' ),
				PackageAdminController::unregistered_recovery_action( $type, $identifier, $token, 'row' )
			);
		}
	}

	public function test_unhydrated_package_retains_generic_provider_failure_without_lookup(): void {
		$package              = new EditBoundaryPackage( 'fixture/fixture.php' );
		$submitted            = new ExternalFixtureProvider( 'gh' );
		$_POST['ran_booster'] = array(
			'action'   => 'edit-plugin',
			'file'     => 'fixture/fixture.php',
			'provider' => 'gh',
		);
		$dashboard            = $this->expecting_failure_dashboard(
			static fn ( mixed $message ): bool => $message instanceof WP_Error
				&& 'ran_booster_unavailable_package_provider' === $message->get_error_code()
				&& 'Booster could not verify the managed package Git provider. No changes were made.' === $message->get_error_message(),
			failure_matcher: self::isInstanceOf( \TypeError::class )
		);
		$this->dispatcher( $dashboard, new ProviderRegistry( array( $submitted ) ), new EditBoundaryPluginRepository( $package ), new EditBoundaryThemeRepository( $package ) )->dispatch_post_requests();
		self::assertSame( 0, $submitted->get_client()->get_requests() );
	}

	/** @return array<string, array{string, string, array<string, string>, ?string}> */
	public static function unavailable_stored_provider_rejections(): array {
		return array(
			'plugin edit'                 => array(
				'edit-plugin',
				'fixture/fixture.php',
				array(
					'file'       => 'fixture/fixture.php',
					'provider'   => 'gh',
					'repository' => 'owner/replacement',
				),
				null,
			),
			'theme edit'                  => array(
				'edit-theme',
				'fixture-theme',
				array(
					'stylesheet' => 'fixture-theme',
					'provider'   => 'gh',
					'repository' => 'owner/replacement',
				),
				null,
			),
			'disabled edit changed field' => array(
				'edit-plugin',
				'fixture/fixture.php',
				array(
					'file'              => 'fixture/fixture.php',
					'provider'          => 'temporarily-offline',
					'repository'        => 'owner/original',
					'credential_id'     => '',
					'branch'            => 'changed-branch',
					'subdirectory'      => '',
					'deployment_policy' => 'disabled',
				),
				'Only turning updates off is allowed until this package\'s stored Git provider is registered again.',
			),
		);
	}

	/** @param array<string, string> $request */
	#[DataProvider( 'unavailable_stored_provider_rejections' )]
	public function test_unavailable_stored_provider_rejects_edit_before_resolving_the_submitted_provider( string $action, string $identifier, array $request, ?string $expected_message ): void {
		$package              = EditBoundaryPackage::make( $identifier, 'temporarily-offline' );
		$plugins              = new EditBoundaryPluginRepository( $package );
		$themes               = new EditBoundaryThemeRepository( $package );
		$submitted            = new ExternalFixtureProvider( 'gh' );
		$_POST['ran_booster'] = array_merge( array( 'action' => $action ), $request );
		$dashboard            = $this->expecting_failure_dashboard(
			static fn ( mixed $message ): bool => $message instanceof WP_Error
				&& 'ran_booster_unavailable_package_provider' === $message->get_error_code()
				&& array( 'feedback' => 'package_edit_failed' ) === $message->get_error_data()
				&& ( null === $expected_message || $expected_message === $message->get_error_message() )
		);

		$this->dispatcher( $dashboard, new ProviderRegistry( array( $submitted ) ), $plugins, $themes )->dispatch_post_requests();

		self::assertSame( 0, $submitted->get_client()->get_requests() );
		self::assertSame( 1, $plugins->lookups + $themes->lookups );
	}

	#[TestWith( array( 'edit-plugin', 'file', 'fixture/fixture.php' ) )]
	#[TestWith( array( 'edit-theme', 'stylesheet', 'fixture-theme' ) )]
	public function test_unavailable_stored_provider_allows_turning_updates_off_without_provider_lookup( string $action, string $identifier_field, string $identifier ): void {
		$GLOBALS['ran_booster_test_capabilities'] = array(
			'manage_options'   => true,
			'activate_plugins' => false,
		);
		$package                                  = EditBoundaryPackage::make( $identifier, 'temporarily-offline', true, 'deployment-profile' );
		$plugins                                  = new EditBoundaryPluginRepository( $package );
		$themes                                   = new EditBoundaryThemeRepository( $package );
		$submitted                                = new ExternalFixtureProvider( 'gh' );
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
		$dashboard                                = $this->expecting_save_dashboard(
			$action,
			static fn ( array $resolved ): bool => 'updates_disabled' === $resolved['repository_check_skipped']
				&& 'disabled' === $resolved['deployment_policy']
				&& 'temporarily-offline' === $resolved['provider']
				&& 'deployment-profile' === $resolved['credential_id']
		);
		$dashboard->expects( self::never() )->method( 'add_message' );

		$result = $this->package_controller( new ProviderRegistry( array( $submitted ) ), $plugins, $themes )->manage( $dashboard, $action, $request, true );

		self::assertSame( 'https://example.test/redirect', $result );
		self::assertSame( 0, $submitted->get_client()->get_requests() );
		self::assertSame( 1, $plugins->lookups + $themes->lookups );
	}

	#[TestWith( array( 'unlink-plugin', 'file', 'fixture/fixture.php' ) )]
	#[TestWith( array( 'unlink-theme', 'stylesheet', 'fixture-theme' ) )]
	public function test_unlink_remains_available_when_the_stored_provider_is_unavailable( string $action, string $identifier_field, string $identifier ): void {
		$package              = EditBoundaryPackage::make( $identifier, 'temporarily-offline' );
		$plugins              = new EditBoundaryPluginRepository( $package );
		$themes               = new EditBoundaryThemeRepository( $package );
		$unlink_input         = array(
			'action'          => $action,
			$identifier_field => $identifier,
		);
		$_POST['ran_booster'] = $unlink_input;

		$dashboard = $this->createMock( Dashboard::class );
		$dashboard->expects( self::never() )->method( 'add_message' );
		$dashboard->expects( self::once() )->method( 'post_package_operation' )->with( $action, $unlink_input );

		$this->dispatcher( $dashboard, new ProviderRegistry(), $plugins, $themes )->dispatch_post_requests();

		self::assertSame( 0, $plugins->lookups + $themes->lookups );
	}

	/** @return array<string, array{bool, ?string, ?string, bool, bool, string, ?string, bool}> */
	public static function package_save_lookup_matrix(): array {
		return array(
			'private package uses package credential'      => array( true, 'deployment-profile', 'public-profile', true, true, 'branch', 'deployment-profile', false ),
			'public branch with lookup profile'            => array( false, null, 'public-profile', true, true, 'branch', 'public-profile', true ),
			'public release with lookup profile'           => array( false, null, 'public-profile', true, true, 'release_asset', 'public-profile', true ),
			'package credential before lookup profile'     => array( false, 'deployment-profile', 'public-profile', true, true, 'branch', 'deployment-profile', false ),
			'package credential without secret authority'  => array( false, 'deployment-profile', 'public-profile', false, true, 'branch', 'deployment-profile', false ),
			'no secret authority falls back to anonymous'  => array( false, null, 'public-profile', false, true, 'branch', null, false ),
			'no lookup profile falls back to anonymous'    => array( false, null, null, true, true, 'branch', null, false ),
			'provider without default lookup is anonymous' => array( false, null, 'public-profile', true, false, 'branch', null, false ),
		);
	}

	#[DataProvider( 'package_save_lookup_matrix' )]
	public function test_a_package_save_follows_package_credential_then_lookup_profile_then_anonymous( bool $is_private, ?string $package_credential, ?string $lookup_profile, bool $authority, bool $supports_default_profile, string $source, ?string $expected_lookup_credential, bool $expected_public_only ): void {
		$GLOBALS['ran_booster_test_capabilities'] = array(
			'manage_options'   => true,
			'activate_plugins' => $authority,
		);
		$package                                  = EditBoundaryPackage::make( 'fixture/fixture.php', 'gh', $is_private, $package_credential );
		if ( 'release_asset' === $source ) {
			$package->set_source( PackageSource::RELEASE_ASSET, 1 );
		}
		$provider  = new CapturingPublicLookupProvider( $supports_default_profile );
		$request   = $this->unchanged_edit_request(
			null === $package_credential
				? array()
				: array(
					'credential_id'          => $package_credential,
					'expected_credential_id' => $package_credential,
				)
		);
		$dashboard = $this->expecting_save_dashboard(
			'edit-plugin',
			static fn ( array $resolved ): bool => ( $package_credential ?? '' ) === $resolved['credential_id']
				&& '0' === $resolved['private']
				&& ! array_key_exists( 'public_lookup_profile_id', $resolved )
		);

		$result = $this->edit_controller( $provider, $package, $this->lookup_store( $lookup_profile ) )->manage( $dashboard, 'edit-plugin', $request, true );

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
		$confirmed_commit = str_repeat( 'a', 40 );
		$confirm_nonce    = wp_create_nonce( PackageAdminController::branch_switch_confirm_nonce_action( 'plugin', 'fixture/fixture.php', $package->get_source_revision(), 'repository-id', 'release/next', '', $confirmed_commit ) );
		$request          = $this->unchanged_edit_request(
			array(
				'branch'                        => 'release/next',
				'confirm_branch_switch'         => '1',
				'confirmed_branch'              => 'release/next',
				'confirmed_commit'              => $confirmed_commit,
				'confirmed_subdirectory'        => '',
				'confirmed_branch_switch_nonce' => $confirm_nonce,
			)
		);
		$dashboard        = $this->expecting_save_dashboard(
			'edit-plugin',
			static fn ( array $resolved ): bool => 'release/next' === $resolved['branch']
				&& is_string( $resolved['selected_commit'] ?? null )
				&& hash_equals( $confirmed_commit, $resolved['selected_commit'] )
				&& '' === $resolved['credential_id']
				&& '0' === $resolved['private']
				&& ! array_key_exists( 'public_lookup_profile_id', $resolved )
				&& ! array_key_exists( 'repository_check_skipped', $resolved )
		);

		$result = $this->edit_controller( $provider, $package, $this->lookup_store( 'public-profile' ) )->manage( $dashboard, 'edit-plugin', $request, true );

		self::assertSame( 'https://example.test/redirect', $result );
		self::assertCount( 1, $provider->requests );
		self::assertSame( 'public-profile', $provider->requests[0]->credential_id );
		self::assertTrue( $provider->requests[0]->public_only );
		self::assertCount( 1, $provider->archive_requests );
		self::assertSame( 'release/next', $provider->archive_requests[0]->ref );
		self::assertSame( 'public-profile', $provider->archive_requests[0]->repository->credential_id );
		self::assertFalse( $provider->archive_requests[0]->repository->private );
	}

	/** @return array<string, array{?string, ?ProviderFailure, string, bool, string}> */
	public static function rejected_save_credentials(): array {
		return array(
			'rejected package credential' => array( 'deployment-profile', null, 'deployment-profile', false, 'The Git provider rejected the selected credential.' ),
			'rejected lookup profile'     => array( null, new ProviderFailure( 'credential_rejected', 401 ), 'public-profile', true, 'The Git provider rejected the credential.' ),
		);
	}

	#[DataProvider( 'rejected_save_credentials' )]
	public function test_a_rejected_package_credential_or_lookup_profile_does_not_fall_through( ?string $package_credential, ?ProviderFailure $failure, string $expected_credential, bool $expected_public_only, string $expected_message ): void {
		$package   = EditBoundaryPackage::make( 'fixture/fixture.php', 'gh', false, $package_credential );
		$provider  = new FailingLookupProvider( 401, $failure );
		$request   = $this->unchanged_edit_request(
			null === $package_credential
				? array()
				: array(
					'credential_id'          => $package_credential,
					'expected_credential_id' => $package_credential,
				)
		);
		$dashboard = $this->expecting_failure_dashboard(
			static fn ( mixed $message ): bool => $message instanceof WP_Error && $expected_message === $message->get_error_message()
		);

		self::assertFalse( $this->edit_controller( $provider, $package, $this->lookup_store( 'public-profile' ) )->manage( $dashboard, 'edit-plugin', $request, true ) );
		self::assertSame( 1, $provider->lookups );
		self::assertSame( $expected_credential, $provider->requests[0]->credential_id );
		self::assertSame( $expected_public_only, $provider->requests[0]->public_only );
	}

	public function test_the_container_supplies_the_public_lookup_profile_store_to_the_package_admin_controller(): void {
		$package   = EditBoundaryPackage::make( 'fixture/fixture.php', 'gh' );
		$provider  = new CapturingPublicLookupProvider();
		$dashboard = $this->createMock( Dashboard::class );
		$dashboard->expects( self::never() )->method( 'add_failure_message' );
		$dashboard->expects( self::once() )->method( 'post_package_operation' )->willReturn( false );

		$providers = new ProviderRegistry( array( $provider ) );
		$container = new CoreContainer();
		foreach ( array(
			Dashboard::class                   => $dashboard,
			ProviderRegistry::class            => $providers,
			SecretsFile::class                 => new SecretsFile( null, array() ),
			PluginRepository::class            => new EditBoundaryPluginRepository( $package ),
			ThemeRepository::class             => new EditBoundaryThemeRepository( $package ),
			ProviderTabLinks::class            => new ProviderTabLinks( static fn (): AdminTabRegistry => new AdminTabRegistry( $providers ) ),
			DeploymentCoordinator::class       => $this->createStub( DeploymentCoordinator::class ),
			SecretsStorageProvisioner::class   => $this->createStub( SecretsStorageProvisioner::class ),
			TemporaryDebugCapture::class       => new TemporaryDebugCapture( null ),
			DeploymentAttemptRepository::class => new DeploymentAttemptRepository( new AttemptRepositoryDatabase(), 'wp_ran_booster_attempts', database_lifecycle: new Database() ),
			PackageRemovalGateway::class       => $this->createStub( PackageRemovalGateway::class ),
		) as $id => $service ) {
			$container->bind( $id, $service );
		}

		$previous_options = $GLOBALS['ran_booster_storage_test_options'] ?? null;
		try {
			$GLOBALS['ran_booster_storage_test_options'][ PublicRepositoryLookupProfileStore::OPTION_NAME ] = array( 'gh' => 'container-public-profile' );
			$_POST['ran_booster'] = $this->unchanged_edit_request();
			$dispatcher           = $container->make( Dispatcher::class );
			self::assertInstanceOf( Dispatcher::class, $dispatcher );
			$dispatcher->dispatch_post_requests();
		} finally {
			if ( null === $previous_options ) {
				unset( $GLOBALS['ran_booster_storage_test_options'] );
			} else {
				$GLOBALS['ran_booster_storage_test_options'] = $previous_options;
			}
		}

		self::assertCount( 1, $provider->requests );
		self::assertSame( 'container-public-profile', $provider->requests[0]->credential_id );
		self::assertTrue( $provider->requests[0]->public_only );
	}

	public function test_invalid_subdirectory_names_the_field_before_provider_resolution(): void {
		$package   = EditBoundaryPackage::make( 'fixture/fixture.php', 'gh' );
		$provider  = new CapturingPublicLookupProvider();
		$request   = $this->unchanged_edit_request(
			array(
				'repository'   => 'owner/replacement',
				'subdirectory' => '../fixture',
			)
		);
		$dashboard = $this->createMock( Dashboard::class );
		$dashboard->expects( self::never() )->method( 'add_failure_message' );
		$dashboard->expects( self::never() )->method( 'post_package_operation' );

		self::assertFalse( $this->edit_controller( $provider, $package )->manage( $dashboard, 'edit-plugin', $request, true ) );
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
		$package = EditBoundaryPackage::make( 'fixture/fixture.php', 'gh', false, 'deployment-profile' );
		$request = array(
			'action'            => 'edit-plugin',
			'file'              => 'fixture/fixture.php',
			'provider'          => 'gh',
			'repository'        => 'owner/replacement',
			'credential_id'     => 'deployment-profile',
			'branch'            => 'main',
			'deployment_policy' => 'manual',
		);

		self::assertSame( 'https://example.test/redirect', $this->edit_controller( new CapturingPublicLookupProvider( false ), $package )->manage( $this->expecting_save_dashboard(), 'edit-plugin', $request, true ) );
	}

	#[TestWith( array( 429 ), 'rate limited' )]
	#[TestWith( array( 502 ), 'bad gateway' )]
	#[TestWith( array( 503 ), 'service unavailable' )]
	#[TestWith( array( 504 ), 'gateway timeout' )]
	public function test_rate_limited_provider_does_not_block_saving_an_unchanged_repository( int $code ): void {
		$package   = EditBoundaryPackage::make( 'fixture/fixture.php', 'gh' );
		$provider  = new FailingLookupProvider( $code );
		$dashboard = $this->expecting_save_dashboard(
			'edit-plugin',
			static fn ( array $resolved ): bool => ( 429 === $code ? 'rate_limited' : '1' ) === $resolved['repository_check_skipped']
				&& 'resolved' === $resolved['provider_repository_identity_source']
				&& 'repository-id' === $resolved['provider_repository_id']
				&& 'owner/original' === $resolved['repository']
		);

		[ $result, $lines ] = $this->capture_logs(
			fn (): bool|string => $this->edit_controller( $provider, $package )->manage( $dashboard, 'edit-plugin', $this->unchanged_edit_request(), true )
		);

		self::assertSame( 'https://example.test/redirect', $result );
		self::assertSame( 1, $provider->lookups, 'The provider is still asked first; only a failure falls back.' );
		self::assertSame( array( '[ran-booster] package repository check skipped {"event":"package_repository_check_skipped","operation":"edit-plugin","outcome_code":"http_' . $code . '","step":"package_repository_resolve"}' ), $lines );
	}

	/** @param array<string, string> $flag */
	#[TestWith( array( array( 'reinstall_after_save' => '1' ), false ), 'reinstall, public package' )]
	#[TestWith( array( array( 'reinstall_after_save' => '1' ), true ), 'reinstall, private package' )]
	public function test_a_save_that_goes_on_to_use_the_provider_does_not_fall_back( array $flag, bool $is_private ): void {
		$package = EditBoundaryPackage::make( 'fixture/fixture.php', 'gh', $is_private, $is_private ? 'deployment-profile' : null );
		$request = $this->unchanged_edit_request( array_merge( $is_private ? array( 'credential_id' => 'deployment-profile' ) : array(), $flag ) );

		$_POST['_ran_booster_reinstall_nonce'] = 'test-nonce'; // The reinstall form carries its own nonce field.
		try {
			$result = $this->edit_controller( new FailingLookupProvider( 429 ), $package )->manage( $this->expecting_failure_dashboard(), 'edit-plugin', $request, true );
		} finally {
			unset( $_POST['_ran_booster_reinstall_nonce'] );
		}

		self::assertFalse( $result );
	}

	#[TestWith( array( 'rate_limited', 403 ) )]
	#[TestWith( array( 'rate_limited_secondary', 403 ) )]
	#[TestWith( array( 'rate_limited', null ) )]
	public function test_a_carried_rate_limit_still_lets_an_unchanged_settings_save_proceed( string $reason, ?int $status ): void {
		$package   = EditBoundaryPackage::make( 'fixture/fixture.php', 'gh' );
		$provider  = new FailingLookupProvider( 0, new ProviderFailure( $reason, $status, retry_after: 60 ) );
		$dashboard = $this->expecting_save_dashboard(
			'edit-plugin',
			static fn ( array $resolved ): bool => 'rate_limited' === $resolved['repository_check_skipped']
		);

		self::assertSame( 'https://example.test/redirect', $this->edit_controller( $provider, $package )->manage( $dashboard, 'edit-plugin', $this->unchanged_edit_request(), true ) );
	}

	#[TestWith( array( 401 ), 'credential rejected' )]
	#[TestWith( array( 403 ), 'access denied' )]
	#[TestWith( array( 404 ), 'not found' )]
	#[TestWith( array( 0 ), 'no code' )]
	public function test_a_provider_failure_notice_never_carries_the_provider_text( int $code ): void {
		$package   = EditBoundaryPackage::make( 'fixture/fixture.php', 'gh' );
		$provider  = new FailingLookupProvider( $code, text: 'sntl-cred-7c1d https://signed.example.test/a.zip?token=sntl-cred-7c1d' );
		$dashboard = $this->expecting_failure_dashboard(
			static fn ( WP_Error $notice ): bool => ! str_contains( $notice->get_error_message() . print_r( $notice->get_error_data(), true ), 'sntl-cred' ), // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_print_r -- Flattens the notice data for the leak assertion.
			static fn ( array $context ): bool => ! str_contains( implode( ' ', $context ), 'sntl-cred' )
		);

		$this->edit_controller( $provider, $package )->manage( $dashboard, 'edit-plugin', $this->unchanged_edit_request(), true );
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
		$dashboard = $this->dashboard();
		if ( 'manual' === $path ) {
			// Unconfigured operations fail every operation through the manual failure path.
			( new PackageAdminController() )->perform( $dashboard, $action, array(), array(), static fn ( WP_Error|array $message ) => $dashboard->add_message( $message ) );
		} elseif ( 'lookup' === $path ) {
			$this->package_controller( new ProviderRegistry( array( new FailingLookupProvider( 404 ) ) ), new EditBoundaryPluginRepository( EditBoundaryPackage::make( 'fixture/fixture.php', 'gh' ) ) )->manage( $dashboard, $action, $this->unchanged_edit_request(), true );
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
		$dashboard = $this->dashboard();
		$dashboard->add_message( new WP_Error( 'ran_booster_example', 'Failed.', array( 'feedback' => 'Not a <key>' ) ) );
		$dashboard->add_message( new WP_Error( 'ran_booster_example', 'Failed.', 'package_edit_failed' ) );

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
		$this->assert_throws(
			fn (): array => $this->manage_package_credential( $action, $own, $choice ),
			\RuntimeException::class,
			message_fragment: 'You do not have sufficient permissions',
			label: 'manage_options=false for ' . $action
		);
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

	public function test_a_credential_authority_refusal_logs_only_its_code(): void {
		$GLOBALS['ran_booster_test_capabilities'] = array( 'activate_plugins' => false );
		$dashboard                                = $this->dashboard();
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

		[ $result, $lines ] = $this->capture_logs(
			fn (): bool|string => $this->package_controller( new ProviderRegistry( array( new CapturingPublicLookupProvider() ) ) )->manage( $dashboard, 'install-plugin', $request, true )
		);

		self::assertFalse( $result );
		self::assertSame( 'package_install_failed', $dashboard->messages[0]['feedback'] );
		self::assertSame( array( '[ran-booster] admin error notice emitted {"diagnostic_id":"ran_booster_credential_authority_missing","event":"admin_notice","source":"admin"}' ), $lines );
	}

	public function test_no_js_lookup_requires_manage_options_and_dispatches_to_wired_repository_picker(): void {
		$provider       = new CapturingPublicLookupProvider();
		$controller     = $this->picker_controller( $provider );
		$dashboard      = $this->createMock( Dashboard::class );
		$lookup_request = array(
			'action'     => 'install-plugin',
			'provider'   => 'gh',
			'repository' => 'owner/example',
			'lookup'     => '1',
		);
		$dashboard->expects( self::never() )->method( 'post_package_operation' );

		// 1. A user with install_plugins but without manage_options is refused before any provider call.
		$GLOBALS['ran_booster_test_capabilities'] = array(
			'install_plugins' => true,
			'manage_options'  => false,
		);
		$this->assert_throws(
			static fn (): bool|string => $controller->manage( $dashboard, 'install-plugin', $lookup_request, true ),
			\RuntimeException::class,
			message_fragment: 'You do not have sufficient permissions',
			label: 'no-JS lookup without manage_options'
		);
		self::assertSame( array(), $provider->requests );

		// 2. An administrator with manage_options runs lookup and records the result for the view.
		$GLOBALS['ran_booster_test_capabilities']['manage_options'] = true;
		self::assertFalse( $controller->manage( $dashboard, 'install-plugin', $lookup_request, true ) );
		self::assertCount( 1, $provider->requests );
		$recorded = PackagePagePresenter::plugin()->take_install_lookup_result();
		self::assertIsArray( $recorded );
		self::assertTrue( $recorded['success'] );
		self::assertSame( 'lookup', $recorded['mode'] );
		self::assertSame( 'Repository found.', $recorded['data']['message'] ?? null );
	}

	public function test_no_js_owner_lookup_with_chosen_credential_dispatches_accessible_mode_with_owner(): void {
		$code     = ProviderCode::parse( 'gh' );
		$provider = new CapturingPublicLookupProvider(
			browse_handler: static fn ( RepositoryBrowseRequest $request ): RepositoryBrowseResult => RepositoryBrowseMode::ACCESSIBLE === $request->get_mode()
				? new RepositoryBrowseResult(
					array(
						new RepositoryDescriptor( $code, 'acme/private-plugin', 'private-plugin', '10', true, 'main', 'team_cred' ),
						new RepositoryDescriptor( $code, 'other/unrelated', 'unrelated', '11', true, 'main', 'team_cred' ),
					)
				)
				: new RepositoryBrowseResult(
					array( new RepositoryDescriptor( $code, 'acme/public-plugin', 'public-plugin', '12', false, 'main', null ) )
				)
		);

		$controller = $this->picker_controller(
			$provider,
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
		$dashboard  = $this->createMock( Dashboard::class );
		$dashboard->expects( self::never() )->method( 'post_package_operation' );

		$GLOBALS['ran_booster_test_capabilities'] = array(
			'install_plugins'  => true,
			'manage_options'   => true,
			'activate_plugins' => true,
		);

		$run_lookup = static function ( string $repository, ?string $credential_id = null ) use ( $controller, $dashboard ): array {
			$request = array(
				'action'     => 'install-plugin',
				'provider'   => 'gh',
				'repository' => $repository,
				'lookup'     => '1',
			) + ( null !== $credential_id ? array( 'credential_id' => $credential_id ) : array() );
			self::assertFalse( $controller->manage( $dashboard, 'install-plugin', $request, true ), $repository );
			$recorded = PackagePagePresenter::plugin()->take_install_lookup_result();
			self::assertIsArray( $recorded, $repository );

			return $recorded;
		};

		$recorded = $run_lookup( 'acme', 'team_cred' );
		self::assertTrue( $recorded['success'] );
		self::assertSame( 'accessible', $recorded['mode'] );
		self::assertCount( 2, $provider->browse_requests );
		self::assertSame( RepositoryBrowseMode::ACCESSIBLE, $provider->browse_requests[0]->get_mode() );
		self::assertSame( RepositoryBrowseMode::PUBLIC_OWNER, $provider->browse_requests[1]->get_mode() );
		self::assertSame( 'acme', $provider->browse_requests[1]->get_owner() );
		self::assertSame( array( 'acme/private-plugin', 'acme/public-plugin' ), array_column( $recorded['data']['repositories'] ?? array(), 'locator' ) );

		// Without a chosen credential, owner lookup stays in public mode; trailing slashes normalize identically.
		foreach ( array(
			array( 'acme', null, 'public', 2, null ),
			array( 'acme/', 'team_cred', 'accessible', 4, 'team_cred' ),
			array( 'acme/', null, 'public', 5, null ),
		) as [ $input, $cred, $mode, $browse_index, $expected_cred ] ) {
			$entry = $run_lookup( $input, $cred );
			self::assertTrue( $entry['success'], $input );
			self::assertSame( $mode, $entry['mode'], $input );
			self::assertSame( RepositoryBrowseMode::PUBLIC_OWNER, $provider->browse_requests[ $browse_index ]->get_mode(), $input );
			self::assertSame( 'acme', $provider->browse_requests[ $browse_index ]->get_owner(), $input );
			self::assertSame( $expected_cred, $provider->browse_requests[ $browse_index ]->get_credential_id(), $input );
		}

		// Malformed slash inputs are still routed to lookup and rejected with invalid_repository_format.
		foreach ( array( '/', '/repo', 'acme//', 'a//b', 'acme/repo/', './', '../', 'bad owner/' ) as $malformed ) {
			$invalid = $run_lookup( $malformed );
			self::assertFalse( $invalid['success'], $malformed );
			self::assertSame( 'lookup', $invalid['mode'], $malformed );
			self::assertSame( 400, $invalid['status'], $malformed );
			self::assertSame( 'invalid_repository_format', $invalid['data']['reason'] ?? null, $malformed );
			self::assertSame( 'Enter a repository in owner/repo format.', $invalid['data']['message'] ?? null, $malformed );
		}
		self::assertCount( 6, $provider->browse_requests, 'Malformed inputs must never trigger a browse call.' );
	}

	#[TestWith( array( '1' ) )]
	#[TestWith( array( 'rate_limited' ) )]
	#[TestWith( array( 'updates_disabled' ) )]
	public function test_a_browser_supplied_skipped_check_marker_is_discarded( string $marker ): void {
		$package   = EditBoundaryPackage::make( 'fixture/fixture.php', 'gh' );
		$dashboard = $this->expecting_save_dashboard(
			'edit-plugin',
			static fn ( array $resolved ): bool => ! array_key_exists( 'repository_check_skipped', $resolved )
		);

		$this->edit_controller( new CapturingPublicLookupProvider(), $package )->manage( $dashboard, 'edit-plugin', $this->unchanged_edit_request( array( 'repository_check_skipped' => $marker ) ), true );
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
			$this->edit_controller( $providers, $package ),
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

			$dispatch_redirect = fn ( string $label ) => $this->assert_throws( static fn () => $dispatcher->dispatch_post_requests(), \RuntimeException::class, exact_message: 'captured-redirect', label: $label );

			$dispatch_redirect( 'scoped package save redirect' );
			self::assertNull( $dispatcher->captured_location );

			unset( $_SERVER['HTTP_HX_TARGET'] );
			$dispatch_redirect( 'full-page HTMX redirect' );
			self::assertIsString( $dispatcher->captured_location );
			self::assertSame(
				array(
					'path'   => '/wp-admin/admin.php?page=ran-booster-plugins&action=edit&package=fixture%2Ffixture.php&saved=1',
					'target' => '#wpbody-content',
					'select' => '#wpbody-content',
					'swap'   => 'outerHTML show:none',
				),
				json_decode( $dispatcher->captured_location, true )
			);

			unset( $_SERVER['HTTP_HX_REQUEST'] );
			$dispatch_redirect( 'native redirect' );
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

			$edit     = fn (): bool|string => $controller->manage( $dashboard, 'edit-plugin', $this->unchanged_edit_request(), true );
			$captured = HtmxResponseCapture::capture( $edit );
			self::assertTrue( $captured->terminated, 'An expired HTMX package mutation must terminate via the shared expired-session responder.' );
			self::assertSame( 422, $captured->status );
			self::assertSame( '#ran-booster-package-mutation-error', $captured->header( 'HX-Retarget' ) );
			self::assertStringContainsString( 'Your session expired. Reload the page and try again.', $captured->body );
			self::assertSame( array(), $GLOBALS['ran_booster_test_nonce_checks'] );

			// Without JavaScript (no HTTP_HX_REQUEST), check_admin_referer() preserves native behaviour.
			unset( $_SERVER['HTTP_HX_REQUEST'] );
			$GLOBALS['ran_booster_test_nonce_valid'] = false;
			$this->assert_throws( $edit, \RuntimeException::class, exact_message: 'Invalid nonce.', label: 'non-HTMX invalid nonce' );
			self::assertSame(
				array( PackageAdminController::package_nonce_action( 'edit-plugin', $this->unchanged_edit_request()['file'] ) ),
				$GLOBALS['ran_booster_test_nonce_checks']
			);

			// A capability failure over HTMX keeps its permission denial and never shows the expired-session message.
			$_SERVER['HTTP_HX_REQUEST']               = 'true';
			$GLOBALS['ran_booster_test_nonce_valid']  = true;
			$GLOBALS['ran_booster_test_capabilities'] = array( 'update_plugins' => false );
			$this->assert_throws( $edit, \RuntimeException::class, exact_message: 'You do not have sufficient permissions to access this page.', label: 'HTMX capability failure' );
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

		$GLOBALS['ran_booster_test_capabilities'] = array_fill_keys(
			array( 'install_plugins', 'install_themes', 'update_plugins', 'update_themes', 'delete_plugins', 'delete_themes', 'activate_plugins', 'deactivate_plugins' ),
			true
		) + array( 'manage_options' => false );

		foreach ( array( 'install-plugin', 'install-theme', 'edit-plugin', 'edit-theme', 'update-plugin', 'update-theme', 'unlink-plugin', 'unlink-theme', 'unlink-delete-plugin', 'unlink-delete-theme', 'recover-plugin', 'recover-theme' ) as $action ) {
			$GLOBALS['ran_booster_test_nonce_checks'] = array();
			$this->assert_throws( static fn (): bool|string => $controller->manage( $dashboard, $action, array( 'action' => $action ), true ), \RuntimeException::class, message_fragment: 'You do not have sufficient permissions', label: $action );
			self::assertSame( array(), $GLOBALS['ran_booster_test_nonce_checks'], $action );
		}

		$bulk_request = array(
			'bulk_action' => BulkPackageAction::QUEUE_UPDATE,
			'identifiers' => array( 'example/example.php' ),
		);
		foreach ( array( 'bulk-plugin', 'bulk-theme' ) as $bulk_action ) {
			$GLOBALS['ran_booster_test_nonce_checks'] = array();
			$this->assert_throws( static fn (): ?string => $controller->manage_bulk( $dashboard, $bulk_action, $bulk_request, true ), \RuntimeException::class, message_fragment: 'You do not have sufficient permissions', label: $bulk_action );
			self::assertSame( array(), $GLOBALS['ran_booster_test_nonce_checks'], $bulk_action );
		}
	}

	/** @return array<string, array{string, array<string, mixed>, int, array<string, bool>, bool, bool}> */
	public static function package_post_error_status_paths(): array {
		return array(
			'mutation guard multisite refusal'       => array( 'install-plugin', array( 'action' => 'install-plugin' ), 403, array(), true, false ),
			'credential authority missing'           => array(
				'install-plugin',
				array(
					'action'        => 'install-plugin',
					'provider'      => 'gh',
					'repository'    => 'owner/repo',
					'credential_id' => 'saved-profile',
				),
				403,
				array(
					'manage_options'   => true,
					'activate_plugins' => false,
				),
				false,
				false,
			),
			'recovery missing fields'                => array( 'recover-plugin', array(), 400, array(), false, false ),
			'recovery missing confirmation checkbox' => array(
				'recover-plugin',
				array(
					'identifier'       => 'example/example.php',
					'adoption_token'   => 'gh:1:11111111-1111-4111-8111-111111111111',
					'digest'           => 'row',
					'installed_digest' => 'files',
				),
				400,
				array(),
				false,
				false,
			),
			'unavailable stored provider'            => array(
				'edit-plugin',
				array(
					'action'            => 'edit-plugin',
					'file'              => 'fixture/fixture.php',
					'provider'          => 'gh',
					'repository'        => 'owner/original',
					'deployment_policy' => 'manual',
				),
				409,
				array(),
				false,
				true,
			),
			'unknown provider repository lookup'     => array(
				'install-plugin',
				array(
					'action'     => 'install-plugin',
					'provider'   => 'missing-provider',
					'repository' => 'owner/repo',
				),
				400,
				array(),
				false,
				false,
			),
		);
	}

	/**
	 * @param array<string, mixed> $request
	 * @param array<string, bool>  $capabilities
	 */
	#[DataProvider( 'package_post_error_status_paths' )]
	public function test_package_post_error_paths_emit_non_200_http_status_headers( string $action, array $request, int $expected_status, array $capabilities, bool $multisite, bool $with_unavailable_stored_package ): void {
		$dashboard = $this->createMock( Dashboard::class );
		$dashboard->expects( self::never() )->method( 'post_package_operation' );

		$GLOBALS['ran_booster_package_mutation_guard_multisite'] = $multisite;
		$GLOBALS['ran_booster_test_capabilities']                = $capabilities;
		$GLOBALS['ran_booster_test_status_header']               = null;

		$providers  = new ProviderRegistry( array( new ExternalFixtureProvider( 'gh' ) ) );
		$controller = $with_unavailable_stored_package
			? $this->edit_controller( $providers, EditBoundaryPackage::make( 'fixture/fixture.php', 'temporarily-offline' ) )
			: $this->package_controller( $providers );

		self::assertFalse( $controller->manage( $dashboard, $action, $request, true ) );
		self::assertSame( $expected_status, $GLOBALS['ran_booster_test_status_header'] );
	}

	/**
	 * Assert that `$callback` throws an exact `$expected_class` exception without swallowing PHPUnit failures.
	 *
	 * @param callable(): mixed        $callback
	 * @param class-string<\Throwable> $expected_class
	 */
	private function assert_throws( callable $callback, string $expected_class, ?string $exact_message = null, ?string $message_fragment = null, string $label = '' ): void {
		try {
			$callback();
		} catch ( \Throwable $failure ) {
			if ( $failure instanceof AssertionFailedError || ! $failure instanceof $expected_class ) {
				throw $failure;
			}
			self::assertSame( $expected_class, $failure::class, $label );
			if ( null !== $exact_message ) {
				self::assertSame( $exact_message, $failure->getMessage(), $label );
			}
			if ( null !== $message_fragment ) {
				self::assertStringContainsString( $message_fragment, $failure->getMessage(), $label );
			}

			return;
		}

		self::fail( '' !== $label ? 'Expected ' . $expected_class . ' for ' . $label . '.' : 'Expected ' . $expected_class . '.' );
	}

	/** Build a real PackageOperationService backed by the given coordinator and repositories. */
	private function package_operation_service( DeploymentCoordinator $deployments, PluginRepository $plugins, ?ThemeRepository $themes = null ): PackageOperationService {
		$themes ??= $this->createStub( ThemeRepository::class );
		$lock     = $this->createStub( WordPressUpdaterLock::class );
		$lock->method( 'acquire' )->willReturn( 'fixture-lock' );
		$lock->method( 'release' )->willReturn( true );

		return new PackageOperationService( $plugins, $themes, $deployments, new PackageRemovalService( $plugins, $themes, $this->createStub( PackageRemovalGateway::class ), null, $lock ), $lock );
	}

	/**
	 * Exercise PackageAdminController::perform() through a real PackageOperationService whose check throws `$code`.
	 *
	 * @return array{0: WP_Error|array<string, mixed>|null, 1: array<string, string>}
	 */
	private function perform_coded_refusal( string $action, string $code ): array {
		$refusal     = new DeploymentCheckFailure( $code, 'Refused.' );
		$deployments = $this->createStub( DeploymentCoordinator::class );
		$deployments->method( 'execute_manual' )->willThrowException( $refusal );
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willThrowException( $refusal );
		$controller = new PackageAdminController( operations: $this->package_operation_service( $deployments, $plugins ) );
		$request    = $this->unchanged_edit_request() + array(
			'stylesheet'   => 'fixture',
			'package_slug' => 'fixture',
		);
		$captured   = array( null, array() );
		$result     = $controller->perform(
			$this->dashboard(),
			$action,
			$request,
			array(),
			static function ( WP_Error|array $message, array $context ) use ( &$captured ): void {
				$captured = array( $message, $context );
			}
		);
		self::assertFalse( $result );

		return $captured;
	}

	/**
	 * Dispatch one recovery authorization boundary case with real PackageRemovalService and mocked lock/repository guards.
	 *
	 * @param array<string, mixed>    $request
	 * @param (callable(): void)|null $on_unlink
	 */
	private function run_recovery_boundary( string $type, string $boundary, string $identifier, string $token, PackageRemovalGateway $gateway, array $request, string $expected_nonce_action, ?callable $on_unlink = null ): bool|string|null {
		$allowed    = 'allowed' === $boundary;
		$plugins    = $this->createMock( PluginRepository::class );
		$themes     = $this->createMock( ThemeRepository::class );
		$repository = 'plugin' === $type ? $plugins : $themes;
		$other      = 'plugin' === $type ? $themes : $plugins;
		$other->expects( self::never() )->method( 'recover_unlink' );
		$repository->expects( $allowed ? self::once() : self::never() )->method( 'recover_unlink' )
			->with( $identifier, $token, 'row', self::isCallable() )
			->willReturnCallback(
				static function ( string $target, string $lifetime, string $digest, callable $guard ) use ( $on_unlink ): PackageMutationResult {
					unset( $target, $lifetime, $digest );
					$guard();
					if ( null !== $on_unlink ) {
						$on_unlink();
					}

					return PackageMutationResult::changed( PackageStorageOperation::DELETE );
				}
			);
		$lock = $this->createMock( WordPressUpdaterLock::class );
		$lock->expects( $allowed ? self::once() : self::never() )->method( 'acquire' )->willReturn( 'fixture-lock' );
		$lock->expects( $allowed ? self::once() : self::never() )->method( 'current_token' )->willReturn( 'fixture-lock' );
		$lock->expects( $allowed ? self::once() : self::never() )->method( 'release' )->with( 'fixture-lock' )->willReturn( true );
		$attempts   = new DeploymentAttemptRepository( new AttemptRepositoryDatabase(), 'wp_ran_booster_attempts', database_lifecycle: $this->createStub( Database::class ) );
		$controller = new PackageAdminController( removals: new PackageRemovalService( $plugins, $themes, $gateway, $attempts, $lock ) );

		$GLOBALS['ran_booster_test_capability_checks']                       = array();
		$GLOBALS['ran_booster_test_nonce_checks']                            = array();
		$GLOBALS['ran_booster_test_capabilities'][ 'update_' . $type . 's' ] = 'capability' !== $boundary;
		$GLOBALS['ran_booster_test_nonce_valid']                             = 'nonce' !== $boundary;
		if ( 'confirmation' === $boundary ) {
			unset( $request['confirm_package_removal'] );
		}
		$dashboard = $this->createMock( Dashboard::class );
		$dashboard->expects( in_array( $boundary, array( 'nonce', 'confirmation' ), true ) ? self::once() : self::never() )->method( 'add_failure_message' );

		$result = null;
		if ( 'capability' === $boundary ) {
			$this->assert_throws(
				static fn (): bool|string => $controller->manage( $dashboard, 'recover-' . $type, $request, true ),
				\RuntimeException::class,
				message_fragment: 'You do not have sufficient permissions',
				label: $type . '-' . $boundary
			);
		} else {
			$result = $controller->manage( $dashboard, 'recover-' . $type, $request, true );
			if ( ! $allowed ) {
				self::assertFalse( $result );
			}
		}
		self::assertSame( array( 'manage_options', 'update_' . $type . 's' ), $GLOBALS['ran_booster_test_capability_checks'] );
		self::assertSame( 'capability' === $boundary ? array() : array( $expected_nonce_action ), $GLOBALS['ran_booster_test_nonce_checks'] );

		return $result;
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
		$dashboard = $this->createMock( Dashboard::class );
		$messages  = array();
		$dashboard->method( 'add_message' )->willReturnCallback(
			static function ( mixed $message ) use ( &$messages ): void {
				$messages[] = $message;
			}
		);
		$dashboard->method( 'post_package_operation' )->willReturn( 'https://example.test/redirect' );

		return array( $this->edit_controller( $provider, $package )->manage( $dashboard, $action, array_merge( $request, $choice ), true ), count( $provider->requests ), $messages );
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

	/** @param array<string, array<string, mixed>> $profiles */
	private function picker_controller( RepositoryProvider $provider, array $profiles = array() ): PackageAdminController {
		$providers = new ProviderRegistry( array( $provider ) );
		$secrets   = $this->createStub( SecretsFile::class );
		$secrets->method( 'credential_profiles' )->willReturn( $profiles );

		return $this->package_controller(
			$providers,
			repository_picker: new RepositoryPickerController( $providers, $secrets, new InMemoryPublicRepositoryLookupProfileStore() )
		);
	}

	private function package_controller( ProviderRegistry $providers, ?PluginRepository $plugins = null, ?ThemeRepository $themes = null, ?PublicRepositoryLookupProfileStore $public_lookup_profiles = null, ?RepositoryPickerController $repository_picker = null ): PackageAdminController {
		return new PackageAdminController( repositories: new PackageRepositoryRequestResolver( $providers ), plugins: $plugins, themes: $themes, providers: $providers, public_lookup_profiles: $public_lookup_profiles, repository_picker: $repository_picker );
	}

	private function edit_controller( ProviderRegistry|RepositoryProvider $providers, Package $package, ?PublicRepositoryLookupProfileStore $public_lookup_profiles = null ): PackageAdminController {
		$registry = $providers instanceof ProviderRegistry ? $providers : new ProviderRegistry( array( $providers ) );

		return $this->package_controller( $registry, new EditBoundaryPluginRepository( $package ), new EditBoundaryThemeRepository( $package ), $public_lookup_profiles );
	}

	/**
	 * @param (callable(mixed): bool)|null                $notice_check
	 * @param (callable(array<string, mixed>): bool)|null $context_check
	 * @return Dashboard&MockObject
	 */
	private function expecting_failure_dashboard( ?callable $notice_check = null, ?callable $context_check = null, mixed $failure_matcher = null ): Dashboard {
		$dashboard = $this->createMock( Dashboard::class );
		$dashboard->expects( self::never() )->method( 'post_package_operation' );
		$expectation = $dashboard->expects( self::once() )->method( 'add_failure_message' );
		$args        = array();
		if ( null !== $context_check ) {
			$args = array( null !== $notice_check ? self::callback( $notice_check ) : self::anything(), $failure_matcher ?? self::anything(), self::callback( $context_check ) );
		} elseif ( null !== $failure_matcher ) {
			$args = array( null !== $notice_check ? self::callback( $notice_check ) : self::anything(), $failure_matcher );
		} elseif ( null !== $notice_check ) {
			$args = array( self::callback( $notice_check ) );
		}
		if ( array() !== $args ) {
			$expectation->with( ...$args );
		}

		return $dashboard;
	}

	/**
	 * @param (callable(array<string, mixed>): bool)|null $resolved_check
	 * @return Dashboard&MockObject
	 */
	private function expecting_save_dashboard( string $action = 'edit-plugin', ?callable $resolved_check = null ): Dashboard {
		$dashboard = $this->createMock( Dashboard::class );
		$dashboard->expects( self::never() )->method( 'add_failure_message' );
		$expectation = $dashboard->expects( self::once() )->method( 'post_package_operation' );
		if ( null !== $resolved_check ) {
			$expectation->with( $action, self::callback( $resolved_check ) );
		}
		$expectation->willReturn( 'https://example.test/redirect' );

		return $dashboard;
	}

	private function lookup_store( ?string $profile ): InMemoryPublicRepositoryLookupProfileStore {
		$store           = new InMemoryPublicRepositoryLookupProfileStore();
		$store->profiles = null === $profile ? array() : array( 'gh' => $profile );

		return $store;
	}

	/**
	 * @template TResult
	 * @param callable(): TResult $callback
	 * @return array{0: TResult, 1: list<string>}
	 */
	private function capture_logs( callable $callback ): array {
		$this->start_log_capture();
		try {
			return array( $callback(), $this->captured_log_lines() );
		} finally {
			$this->stop_log_capture();
		}
	}

	/** @param list<array<string, mixed>> $messages */
	private function render_notices( array $messages ): string {
		$messages = array_values( $messages );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/notices.php';

		return (string) ob_get_clean();
	}

	/**
	 * @param array<string, mixed> $overrides
	 * @return array<string, mixed>
	 */
	private function unchanged_edit_request( array $overrides = array() ): array {
		return array_merge(
			array(
				'action'            => 'edit-plugin',
				'file'              => 'fixture/fixture.php',
				'provider'          => 'gh',
				'repository'        => 'owner/original',
				'credential_id'     => '',
				'branch'            => 'main',
				'subdirectory'      => '',
				'deployment_policy' => 'manual',
			),
			$overrides
		);
	}

	private function dispatcher( Dashboard $dashboard, ProviderRegistry $providers, PluginRepository $plugins, ThemeRepository $themes ): Dispatcher {
		return new Dispatcher( $dashboard, $providers, new SecretsFile( null, array() ), new ManagedPackageWebhookAuthorityResolver( $plugins, $themes ), $this->package_controller( $providers, $plugins, $themes ), $this->createStub( WordPressUpdaterLock::class ) );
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
	public function booster_plugin_from_file( mixed $file ): Package {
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
	public function booster_theme_from_stylesheet( mixed $stylesheet ): Package {
		++$this->lookups;

		return $this->package;
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Focused dispatcher fixtures stay beside their tests.
class CapturingPublicLookupProvider implements RepositoryProvider, RepositoryBrowser {

	use SuppliesProviderDiagnostics;

	/** @var list<RepositoryLookupRequest> */
	public array $requests = array();

	/** @var list<ArchiveRequest> */
	public array $archive_requests = array();

	/** @var list<RepositoryBrowseRequest> */
	public array $browse_requests = array();

	/** @param (\Closure(RepositoryBrowseRequest): RepositoryBrowseResult)|null $browse_handler */
	public function __construct(
		private readonly bool $supports_default_public_profile = true,
		private readonly ?\Closure $browse_handler = null
	) {
	}

	public function get_metadata(): ProviderMetadata {
		return new ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub', 'https://example.test/', 'Owner', archive_api_version: 2 );
	}

	public function get_public_repository_browse_metadata(): PublicRepositoryBrowseMetadata {
		return new PublicRepositoryBrowseMetadata( $this->supports_default_public_profile );
	}

	public function browse_repositories( RepositoryBrowseRequest $request ): RepositoryBrowseResult {
		$this->browse_requests[] = $request;

		return null !== $this->browse_handler ? ( $this->browse_handler )( $request ) : new RepositoryBrowseResult( array() );
	}

	public function resolve_repository( RepositoryLookupRequest $request ): RepositoryDescriptor {
		$this->requests[] = $request;

		return new RepositoryDescriptor( ProviderCode::parse( 'gh' ), $request->locator, 'replacement', 'repository-id', false, 'main', $request->credential_id );
	}

	public function prepare_archive( ArchiveRequest $request ): PreparedArchive {
		$this->archive_requests[] = $request;
		return new ExternalFixturePreparedArchive( 'https://example.test/unused.zip', str_repeat( 'a', 40 ) );
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Focused dispatcher fixtures stay beside their tests.
final class FailingLookupProvider extends CapturingPublicLookupProvider {

	public int $lookups = 0;

	public function __construct(
		private readonly int $code,
		private readonly ?ProviderFailure $failure = null,
		private readonly bool $after_lookup = false,
		private readonly string $text = 'Provider lookup failed.'
	) {
		parent::__construct( true );
	}

	public function resolve_repository( RepositoryLookupRequest $request ): RepositoryDescriptor {
		$this->requests[] = $request;
		++$this->lookups;
		if ( $this->after_lookup ) {
			return new RepositoryDescriptor( ProviderCode::parse( 'gh' ), 'owner/original', 'fixture', 'repository-id', false, 'main', null );
		}

		throw null === $this->failure
			? new \RuntimeException( $this->text, $this->code )
			: new ProviderRequestFailed( $this->failure );
	}

	public function prepare_archive( ArchiveRequest $request ): PreparedArchive {
		unset( $request );
		throw null === $this->failure ? new \RuntimeException( $this->text, $this->code ) : new ProviderRequestFailed( $this->failure );
	}
}
