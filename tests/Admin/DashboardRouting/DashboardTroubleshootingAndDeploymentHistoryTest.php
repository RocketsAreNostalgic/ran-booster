<?php
/**
 * Dashboard troubleshooting diagnostics, health check, debug capture, release-check activity fallback, and deployment history pagination tests.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin\DashboardRouting;

use PHPUnit\Framework\Attributes\DataProvider;
use RAN\Admin\DeploymentAdminPresenter;
use RAN\Logging\TemporaryDebugCapture;
use RAN\ManagedRepository;
use RAN\RepositoryProvider\ProviderDiagnosticResult;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\Secrets\SecretsFile;
use RAN\Storage\PackageStorageFailure;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\Tests\Admin\Support\GitHubSupplierState;
use RAN\Tests\RepositoryProvider\Support\ShippedSecretPolicyCatalog;
use RAN\Troubleshooting\LocalTroubleshootingService;
use RAN\Troubleshooting\TroubleshootingService;
use RuntimeException;

final class DashboardTroubleshootingAndDeploymentHistoryTest extends DashboardIndexRoutingTestCase {

	public function test_troubleshooting_results_render_only_in_the_same_dashboard_request(): void {
		$_GET['tab'] = 'troubleshooting';
		$secrets     = new SecretsFile( '/path/that/does/not/exist.php', array(), ShippedSecretPolicyCatalog::create() );
		$providers   = $this->providers();
		$local       = new class( $secrets ) extends LocalTroubleshootingService {
			public function diagnose(): array {
				$results = array();
				foreach ( array( 'one', 'two', 'three', 'four', 'five' ) as $code ) {
					$results[] = new ProviderDiagnosticResult(
						ProviderDiagnosticResult::PASSED,
						'local.' . $code,
						'The local check passed.',
						'No action is required.'
					);
				}

				return array(
					'results' => $results,
					'partial' => false,
				);
			}
		};
		$service     = new TroubleshootingService( $local, $providers );
		$dashboard   = $this->dashboard( $secrets, $service );

		self::assertFalse( $dashboard->get_index()['data']['troubleshooting']['ran'] );
		$dashboard->post_run_troubleshooting( array( 'provider' => 'gh' ) );
		self::assertTrue( $dashboard->get_index()['data']['troubleshooting']['ran'] );
		self::assertCount( 5, $dashboard->get_index()['data']['troubleshooting']['results'] );
		self::assertFalse( $this->dashboard( $secrets, $service )->get_index()['data']['troubleshooting']['ran'] );
	}

	/** @return iterable<string,array{string}> */
	public static function diagnostics_selection_states(): iterable {
		foreach ( array( 'bundled', 'add-on', 'unknown' ) as $state ) {
			yield $state => array( $state );
		}
	}

	#[DataProvider( 'diagnostics_selection_states' )]
	public function test_diagnostics_full_and_enhanced_submissions_preserve_one_safe_installation_snapshot( string $state ): void {
		$_GET      = array(
			'tab'   => 'troubleshooting',
			'panel' => 'diagnostics',
		);
		$secrets   = new SecretsFile( '/path/that/does/not/exist.php', array(), ShippedSecretPolicyCatalog::create() );
		$providers = $this->providers();
		$supplier  = 'unknown' === $state ? null : new \RAN\Admin\GitHubSupplierNotice( GitHubSupplierState::apply( $providers, 'bundled' === $state ? ProviderRegistry::GITHUB_BUNDLED : 'supplier-fixture-a', 'bundled' === $state ? array() : array( 'supplier-fixture-a' ) ) );
		$providers->seal();
		$local   = new class( $secrets ) extends LocalTroubleshootingService {
			public int $runs = 0;
			public function diagnose(): array {
				++$this->runs;
				return array(
					'results' => array( new ProviderDiagnosticResult( ProviderDiagnosticResult::PASSED, 'local.submission_' . $this->runs, 'Current local result.', 'No action is required.' ) ),
					'partial' => false,
				);
			}
		};
		$service = new TroubleshootingService( $local, $providers );
		$initial = $this->dashboard( $secrets, $service, providers: $providers, github_supplier: $supplier )->get_index()['data'];
		$page    = $this->diagnostics_document( $this->render_diagnostics_page( $initial ) );
		$this->assert_diagnostics_snapshot( $page, null );

		for ( $submission = 1; $submission <= 3; ++$submission ) {
			$dashboard = $this->dashboard( $secrets, $service, providers: $providers, github_supplier: $supplier );
			$dashboard->post_run_troubleshooting( array( 'provider' => 'gh' ) );
			unset( $_GET['panel'] );
			$data = $dashboard->get_index()['data'];
			self::assertSame( 'diagnostics', $data['troubleshooting_panel'] );
			$page = $this->diagnostics_document( $this->render_diagnostics_page( $data ) );
			$this->assert_diagnostics_snapshot( $page, $submission );
		}

		for ( $submission = 4; $submission <= 6; ++$submission ) {
			$dashboard = $this->dashboard( $secrets, $service, providers: $providers, github_supplier: $supplier );
			$dashboard->post_run_troubleshooting( array( 'provider' => 'gh' ) );
			$response = $this->diagnostics_document( $dashboard->render_troubleshooting_diagnostics_region() );
			$target   = $this->diagnostics_nodes( new \DOMXPath( $page ), '//*[@id="ran-booster-troubleshooting-diagnostics-region"]' )->item( 0 );
			self::assertInstanceOf( \DOMElement::class, $target );
			// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM owns this property name; exercise the actual browser replacement document.
			$parent = $target->parentNode;
			self::assertNotNull( $parent );
			$body = $response->getElementsByTagName( 'body' )->item( 0 );
			self::assertInstanceOf( \DOMElement::class, $body );
			// Apply the complete response, including any accidentally returned siblings.
			// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM owns this property name; exercise the actual browser replacement document.
			foreach ( iterator_to_array( $body->childNodes ) as $child ) {
				$parent->insertBefore( $page->importNode( $child, true ), $target );
			}
			$parent->removeChild( $target );
			$this->assert_diagnostics_snapshot( $page, $submission );
		}
	}

	/** @param array<string,mixed> $data */
	private function render_diagnostics_page( array $data ): string {
		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Bind the actual Dashboard payload to its production view.
		extract( $data );
		ob_start();
		try {
			require dirname( __DIR__, 3 ) . '/views/troubleshooting.php';
			return (string) ob_get_contents();
		} finally {
			ob_end_clean();
		}
	}

	private function diagnostics_document( string $html ): \DOMDocument {
		$document = new \DOMDocument();
		$previous = libxml_use_internal_errors( true );
		try {
			self::assertTrue( $document->loadHTML( '<!doctype html><html><body>' . $html . '</body></html>' ) );
		} finally {
			libxml_clear_errors();
			libxml_use_internal_errors( $previous );
		}
		return $document;
	}

	/** @return \DOMNodeList<\DOMNode|\DOMNameSpaceNode> */
	private function diagnostics_nodes( \DOMXPath $xpath, string $query ): \DOMNodeList {
		$nodes = $xpath->query( $query );
		self::assertNotFalse( $nodes );
		return $nodes;
	}

	private function assert_diagnostics_snapshot( \DOMDocument $page, ?int $submission ): void {
		$xpath = new \DOMXPath( $page );
		self::assertSame( 1, $this->diagnostics_nodes( $xpath, '//*[@id="ran-booster-troubleshooting-diagnostics-region"]' )->length );
		self::assertSame( 1, $this->diagnostics_nodes( $xpath, '//h3[normalize-space(.)="Run diagnostics"]' )->length );
		self::assertSame( 1, $this->diagnostics_nodes( $xpath, '//form[@hx-target="#ran-booster-troubleshooting-diagnostics-region"]' )->length );
		self::assertSame( 0, $this->diagnostics_nodes( $xpath, '//*[@id="ran-booster-installation-details" or @id="ran-booster-troubleshooting-report"]' )->length );
		self::assertSame( null === $submission ? 0 : 1, $this->diagnostics_nodes( $xpath, '//*[@id="ran-booster-troubleshooting-results"]' )->length );
		self::assertSame( null === $submission ? 1 : 2, $this->diagnostics_nodes( $xpath, '//*[@id="ran-booster-troubleshooting-diagnostics-region"]//*[@data-ran-booster-card="troubleshooting"]' )->length );
		self::assertSame( null === $submission ? 0 : 1, $this->diagnostics_nodes( $xpath, '//*[@id="ran-booster-troubleshooting-diagnostics-region"]//div[contains(@class, "ran-booster-troubleshooting__results-card")]//*[@id="ran-booster-troubleshooting-results"]' )->length );
		if ( null !== $submission ) {
			$results = $this->diagnostics_nodes( $xpath, '//*[@id="ran-booster-troubleshooting-results"]' )->item( 0 );
			self::assertInstanceOf( \DOMElement::class, $results );
			// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM owns this property name.
			self::assertStringContainsString( 'local.submission_' . $submission, $results->textContent );
			if ( $submission > 1 ) {
				// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM owns this property name.
				self::assertStringNotContainsString( 'local.submission_' . ( $submission - 1 ), $page->textContent );
			}
		}
	}

	public function test_installation_health_check_is_capability_gated_cached_and_isolated(): void {
		$provisioner = $this->createMock( \RAN\Secrets\SecretsStorageProvisioner::class );
		$provisioner->expects( self::once() )->method( 'status' )->willReturn( \RAN\Secrets\SecretsStorageProvisioningResult::storage_healthy( '/private/secrets.json', 'manual' ) );
		$dashboard                 = $this->dashboard( $this->throwing_secrets(), secrets_storage: $provisioner );
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_GET                      = array(
			'tab'   => 'troubleshooting',
			'panel' => 'installation',
		);
		self::assertSame( 'unknown', $dashboard->storage_installation_projection()['state'] );
		$initial_state = $dashboard->get_index()['data']['troubleshooting']['storage']['state'];
		$cached_state  = $dashboard->get_index()['data']['troubleshooting']['storage']['state'];
		self::assertSame( array( 'healthy', 'healthy' ), array( $initial_state, $cached_state ) );
	}

	public function test_installation_health_check_skips_other_requests_and_both_missing_capabilities(): void {
		foreach ( array( array( 'POST', 'installation', true, true ), array( 'GET', 'support-report', true, true ), array( 'GET', 'diagnostics', true, true ), array( 'GET', 'installation', false, true ), array( 'GET', 'installation', true, false ) ) as list( $method, $panel, $manage, $activate ) ) {
			$provisioner = $this->createMock( \RAN\Secrets\SecretsStorageProvisioner::class );
			$provisioner->expects( self::never() )->method( 'status' );
			$GLOBALS['ran_booster_test_capabilities'] = array(
				'manage_options'   => $manage,
				'activate_plugins' => $activate,
			);
			$_SERVER['REQUEST_METHOD']                = $method;
			$_GET                                     = array(
				'tab'   => 'troubleshooting',
				'panel' => $panel,
			);
			$this->dashboard( $this->throwing_secrets(), secrets_storage: $provisioner )->get_index();
		}
	}

	public function test_installation_health_check_does_not_write_to_capture(): void {
		$directory = sys_get_temp_dir() . '/ran-booster-storage-check-' . bin2hex( random_bytes( 6 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Disposable capture fixture.
		self::assertTrue( mkdir( $directory, 0700 ) );
		$capture = new TemporaryDebugCapture( $directory . '/secrets.json' );
		try {
			$capture->start();
			\RAN\Logging\BoosterLogger::configure_capture( $capture );
			$provisioner = $this->createMock( \RAN\Secrets\SecretsStorageProvisioner::class );
			$provisioner->expects( self::once() )->method( 'status' )->willReturn( \RAN\Secrets\SecretsStorageProvisioningResult::unsupported( 'test_unavailable', 'Unavailable.' ) );
			$_SERVER['REQUEST_METHOD'] = 'GET';
			$_GET                      = array(
				'tab'   => 'troubleshooting',
				'panel' => 'installation',
			);
			$this->dashboard( $this->throwing_secrets(), secrets_storage: $provisioner )->get_index();
			self::assertSame( array(), $capture->snapshot()['entries'] );
		} finally {
			\RAN\Logging\BoosterLogger::configure_capture( null );
			$capture->delete();
			foreach ( array( $directory . '/ran-booster-debug.php.lock', $directory . '/ran-booster-debug.php' ) as $path ) {
				if ( is_file( $path ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Disposable capture fixture cleanup.
					unlink( $path );
				}
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Disposable capture fixture cleanup.
			rmdir( $directory );
		}
	}

	public function test_installation_health_check_failure_does_not_hide_installation(): void {
		$provisioner = $this->createMock( \RAN\Secrets\SecretsStorageProvisioner::class );
		$provisioner->expects( self::once() )->method( 'status' )->willThrowException( new RuntimeException( 'private failure' ) );
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_GET                      = array(
			'tab'   => 'troubleshooting',
			'panel' => 'installation',
		);
		$data                      = $this->dashboard( $this->throwing_secrets(), secrets_storage: $provisioner )->get_index()['data'];
		self::assertSame( 'unavailable', $data['troubleshooting']['storage']['state'] );
		self::assertStringNotContainsString( 'private failure', $data['troubleshooting']['storage']['message'] );
	}

	public function test_fixed_troubleshooting_routes_and_their_default(): void {
		$dashboard = $this->dashboard( $this->throwing_secrets() );
		foreach ( array(
			array( null, 'installation' ),
			array( 'installation', 'installation' ),
			array( 'diagnostics', 'diagnostics' ),
			array( 'activity', 'activity' ),
			array( 'logging', 'logging' ),
			array( 'support-report', 'support-report' ),
		) as list( $panel, $expected ) ) {
			$_GET = array( 'tab' => 'troubleshooting' );
			if ( null !== $panel ) {
				$_GET['panel'] = $panel;
			}
			self::assertSame( $expected, $dashboard->get_index()['data']['troubleshooting_panel'] );
		}
	}

	public function test_deployment_activity_uses_its_own_read_payload_without_diagnostics_results(): void {
		$_GET = array(
			'tab'   => 'troubleshooting',
			'panel' => 'activity',
		);

		$data = $this->dashboard( $this->throwing_secrets() )->get_index()['data'];

		self::assertSame( 'activity', $data['troubleshooting_panel'] );
		self::assertSame( array(), $data['troubleshooting'] );
		self::assertTrue( $data['deployment_activity']['unavailable'] );
		self::assertSame( 'list', $data['deployment_activity']['mode'] );
	}

	public function test_debug_capture_uses_only_its_bounded_file_payload(): void {
		$directory = sys_get_temp_dir() . '/ran-booster-dashboard-capture-' . bin2hex( random_bytes( 6 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Disposable focused fixture setup.
		self::assertTrue( mkdir( $directory, 0700 ) );
		$capture = new TemporaryDebugCapture( $directory . '/secrets.json' );

		try {
			$capture->start();
			self::assertTrue( $capture->append( '[ran-booster] safe dashboard event' ) );
			$_GET = array(
				'tab'   => 'troubleshooting',
				'panel' => 'logging',
			);

			$data = $this->dashboard( $this->throwing_secrets(), null, null, null, null, null, $capture )->get_index()['data'];

			self::assertSame( 'logging', $data['troubleshooting_panel'] );
			self::assertSame( array(), $data['troubleshooting'] );
			self::assertSame( 'active', $data['debug_capture']['state'] );
			self::assertSame( 'ran-booster-debug.php', $data['debug_capture']['filename'] );
			self::assertSame( $directory . '/ran-booster-debug.php', $data['debug_capture']['configured_path'] );
			$GLOBALS['ran_booster_test_capabilities']['activate_plugins'] = false;
			$limited = $this->dashboard( $this->throwing_secrets(), null, null, null, null, null, $capture )->get_index()['data'];
			self::assertNull( $limited['debug_capture']['configured_path'] );
			unset( $GLOBALS['ran_booster_test_capabilities']['activate_plugins'] );
			self::assertStringContainsString( '[ran-booster] safe dashboard event', $data['debug_capture']['content'] );
			self::assertArrayNotHasKey( 'deployment_activity', $data );
		} finally {
			$capture->delete();
			foreach ( array( $directory . '/ran-booster-debug.php.lock', $directory . '/ran-booster-debug.php' ) as $path ) {
				if ( is_file( $path ) || is_link( $path ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Disposable focused fixture cleanup.
					unlink( $path );
				}
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Disposable focused fixture cleanup.
			rmdir( $directory );
		}
	}

	public function test_package_overview_reads_branch_activity_only(): void {
		$database       = new DashboardActivityWpdb();
		$database->rows = array( DashboardActivityWpdb::attempt( 1, 'succeeded' ) );
		$attempts       = $this->deployment_attempts( $database );
		$branch         = $this->managed_package( 'plugin/branch.php', 'Branch Plugin', 'branch-repository' );
		$release        = $this->managed_package(
			'plugin/release.php',
			'Release Plugin',
			'release-repository',
			\RAN\PackageSource::RELEASE_ASSET
		);

		$activity = ( new DeploymentAdminPresenter( attempts: $attempts ) )->package_activity( array( $branch, $release ), 'plugin' );

		self::assertFalse( $activity['unavailable'] );
		self::assertArrayHasKey( 'plugin/branch.php', $activity['items'] );
		self::assertArrayNotHasKey( 'plugin/release.php', $activity['items'] );
	}

	/**
	 * @param list<mixed> $reads Scripted activity reads in the order the presenter issues them.
	 * @return array{0: array<string, mixed>, 1: list<string>}
	 */
	private function release_check_activity( array $reads, \RAN\Deployment\DeploymentPolicy $policy = \RAN\Deployment\DeploymentPolicy::DISABLED ): array {
		require_once dirname( __DIR__, 2 ) . '/Activity/ActivityWordPressFunctions.php';
		require_once dirname( __DIR__, 2 ) . '/Activity/ActivityConnection.php';
		$GLOBALS['ran_booster_activity_options'][ \RAN\Activity\ActivityStore::VERSION_OPTION ]     = \RAN\Activity\ActivityStore::SCHEMA_VERSION;
		$GLOBALS['ran_booster_storage_test_options'][ \RAN\Activity\ActivityStore::VERSION_OPTION ] = \RAN\Activity\ActivityStore::SCHEMA_VERSION;
		$connection               = new \RAN\Tests\Activity\ActivityConnection();
		$connection->read_results = $reads;
		$package                  = $this->managed_package( 'example/example.php', 'Example Plugin', 'repository-1', \RAN\PackageSource::RELEASE_ASSET, policy: $policy );
		$presenter                = new DeploymentAdminPresenter( attempts: $this->deployment_attempts( new DashboardActivityWpdb() ), activity_store: new \RAN\Activity\ActivityStore( $connection ) );
		$activity                 = $presenter->package_activity( array( $package ), 'plugin' );

		return array( $activity['items']['example/example.php']['check'] ?? array(), $connection->queries );
	}

	public function test_a_release_check_from_an_earlier_settings_revision_is_kept_beside_an_empty_exact_summary(): void {
		$earlier = (object) array(
			'id'      => '7',
			'status'  => 'succeeded',
			'sort_at' => '2026-07-20 10:00:00',
		);
		// Exact summary: latest and observation are empty; the cross-revision reads then find the earlier row.
		[ $check, $queries ] = $this->release_check_activity( array( array(), array(), array( $earlier ), array( $earlier ) ) );

		self::assertTrue( $check['available'] );
		self::assertNull( $check['latest'], 'The exact-context summary stays empty after the settings change.' );
		self::assertSame( '2026-07-20 10:00:00', $check['earlier']['sort_at'] ?? null );
		self::assertSame( '2026-07-20 10:00:00', $check['earlier_observation']['sort_at'] ?? null );
		self::assertCount( 4, $queries );
		self::assertStringContainsString( 'context_key', $queries[0] );
		self::assertStringContainsString( "effect <> 'none'", $queries[2] );
		self::assertStringNotContainsString( 'context', $queries[2], 'The cross-revision read ignores the settings context.' );
		self::assertStringNotContainsString( 'context', $queries[3], 'Only the passive fallback ignores the settings context.' );
	}

	public function test_an_enabled_release_package_never_reads_across_settings_revisions(): void {
		[ $check, $queries ] = $this->release_check_activity( array( array(), array(), array() ), \RAN\Deployment\DeploymentPolicy::MANUAL );

		self::assertArrayNotHasKey( 'earlier_observation', $check );
		self::assertCount( 3, $queries );
		self::assertStringNotContainsString( 'context', $queries[2], 'The third read is the ordinary fallback, not an established cross-revision read.' );
		self::assertStringNotContainsString( "effect <> 'none'", $queries[2] );
	}

	public function test_a_real_settings_revision_bump_keeps_the_established_release_observation(): void {
		require_once dirname( __DIR__, 2 ) . '/Activity/ActivityWordPressFunctions.php';
		require_once dirname( __DIR__, 2 ) . '/Activity/ActivityConnection.php';
		$GLOBALS['ran_booster_activity_options'][ \RAN\Activity\ActivityStore::VERSION_OPTION ]     = \RAN\Activity\ActivityStore::SCHEMA_VERSION;
		$GLOBALS['ran_booster_storage_test_options'][ \RAN\Activity\ActivityStore::VERSION_OPTION ] = \RAN\Activity\ActivityStore::SCHEMA_VERSION;
		$package = \RAN\Plugin::from_wp_array(
			'example/example.php',
			array(
				'Name'        => 'Example',
				'PluginURI'   => '',
				'Version'     => '1.0.0',
				'Description' => '',
				'Author'      => '',
				'AuthorURI'   => '',
				'TextDomain'  => '',
				'DomainPath'  => '',
				'Network'     => false,
				'Title'       => 'Example',
				'AuthorName'  => '',
			)
		);
		$package->set_repository( new ManagedRepository( 'gh', 'owner/example', 'repository-1', 'main' ) );
		$package->set_adoption_token( 'gh:repository-1:11111111-1111-4111-8111-111111111111' );
		$package->set_source( \RAN\PackageSource::RELEASE_ASSET, 1 );
		$package->set_deployment_policy( \RAN\Deployment\DeploymentPolicy::DISABLED );
		$evidence = new \RAN\Deployment\RepositoryBranchCheckEvidenceStore();
		$before   = $evidence->activity_context( 'plugin', $package, 'release.check' )['context'];

		// Saving settings advances the source revision, which is part of the Activity context.
		$package->set_source( \RAN\PackageSource::RELEASE_ASSET, 2 );
		$after = $evidence->activity_context( 'plugin', $package, 'release.check' )['context'];
		self::assertNotSame( $before, $after );

		$observed                 = (object) array(
			'id'      => '7',
			'status'  => 'succeeded',
			'sort_at' => '2026-07-20 10:00:00',
			'facts'   => '{"relationship":"newer","candidate_version":"1.2.0"}',
		);
		$connection               = new \RAN\Tests\Activity\ActivityConnection();
		$connection->read_results = array( array(), array(), array( $observed ), array( $observed ) );
		$presenter                = new DeploymentAdminPresenter( attempts: $this->deployment_attempts( new DashboardActivityWpdb() ), activity_store: new \RAN\Activity\ActivityStore( $connection ) );
		$check                    = $presenter->package_activity( array( $package ), 'plugin' )['items']['example/example.php']['check'] ?? array();

		self::assertContains( $after, $connection->prepared[0]['args'], 'The exact summary reads the new revision context.' );
		self::assertNull( $check['observation'] ?? null );
		self::assertSame(
			array(
				'version' => '1.2.0',
				'at'      => '2026-07-20 10:00:00',
			),
			\RAN\Admin\PastReleaseObservation::from_record( (array) ( $check['earlier_observation'] ?? null ) )
		);
	}

	public function test_an_unchanged_release_check_context_is_current_and_never_reads_the_fallback(): void {
		$current             = (object) array(
			'id'      => '8',
			'status'  => 'succeeded',
			'sort_at' => '2026-07-21 10:00:00',
		);
		[ $check, $queries ] = $this->release_check_activity( array( array( $current ), array( $current ) ) );

		self::assertTrue( $check['available'] );
		self::assertSame( '2026-07-21 10:00:00', $check['latest']['sort_at'] ?? null );
		self::assertArrayNotHasKey( 'earlier', $check );
		self::assertArrayNotHasKey( 'earlier_observation', $check );
		self::assertCount( 2, $queries );
	}

	public function test_a_failed_fallback_read_is_unavailable_not_an_empty_history(): void {
		[ $check ] = $this->release_check_activity( array( array(), array(), array(), false ) );

		self::assertFalse( $check['available'] );
		self::assertArrayNotHasKey( 'earlier', $check );
	}

	public function test_short_deployment_history_does_not_offer_an_older_page(): void {
		$database       = new DashboardActivityWpdb();
		$database->rows = array_map( static fn ( int $id ): array => DashboardActivityWpdb::attempt( $id, 'succeeded' ), range( 1, 9 ) );
		$_GET           = array(
			'tab'   => 'troubleshooting',
			'panel' => 'activity',
		);

		$data = $this->dashboard(
			$this->throwing_secrets(),
			null,
			null,
			$this->deployment_attempts( $database )
		)->get_index()['data']['deployment_activity'];

		self::assertSame( array(), $data['items'] );
		self::assertNull( $data['next_cursor'] );
		self::assertFalse( $data['has_cursor'] );
	}

	public function test_deployment_activity_provides_exact_managed_package_settings_urls(): void {
		$database       = new DashboardActivityWpdb();
		$database->rows = array( DashboardActivityWpdb::attempt( 1, 'failed' ) );
		$plugins        = $this->createStub( PluginRepository::class );
		$themes         = $this->createStub( ThemeRepository::class );
		$plugins->method( 'all_deployment_plugins' )->willReturn(
			array(
				'plugin/example.php' => $this->managed_package( 'plugin/example.php', 'Example Plugin', 'repository-1' ),
			)
		);
		$themes->method( 'all_deployment_themes' )->willReturn(
			array(
				'example-theme' => $this->managed_package( 'example-theme', 'Example Theme', 'repository-2' ),
			)
		);
		$_GET = array(
			'tab'   => 'troubleshooting',
			'panel' => 'activity',
		);

		$data = $this->dashboard(
			$this->throwing_secrets(),
			null,
			null,
			$this->deployment_attempts( $database ),
			$plugins,
			$themes
		)->get_index()['data']['deployment_activity'];

		self::assertSame(
			'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=plugin%2Fexample.php',
			$this->canonical_query_url( $data['package_settings_urls']['plugin']['example'] )
		);
		self::assertSame(
			'https://example.test/wp-admin/admin.php?page=ran-booster-themes&package=example-theme',
			$data['package_settings_urls']['theme']['example']
		);
		self::assertSame(
			'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=plugin%2Fexample.php',
			$this->canonical_query_url( $data['package_settings_urls']['plugin']['plugin/example.php'] )
		);
		self::assertSame(
			'https://example.test/wp-admin/admin.php?page=ran-booster-themes&package=example-theme',
			$data['package_settings_urls']['theme']['example-theme']
		);
		self::assertSame( 'Example Plugin', $data['package_display_names']['plugin']['plugin/example.php'] );
		self::assertSame( 'Example Plugin', $data['package_display_names']['plugin']['example'] );
		self::assertSame( 'Example Theme', $data['package_display_names']['theme']['example-theme'] );
	}

	public function test_activity_release_check_subjects_link_managed_packages_and_fall_back_for_unmanaged_packages(): void {
		require_once dirname( __DIR__, 2 ) . '/Activity/ActivityWordPressFunctions.php';
		$GLOBALS['ran_booster_activity_options'][ \RAN\Activity\ActivityStore::VERSION_OPTION ] = \RAN\Activity\ActivityStore::SCHEMA_VERSION;
		$database                = new DashboardActivityWpdb();
		$database->activity_rows = array(
			array(
				'id'               => 10,
				'sort_at'          => '2026-10-12 18:00:00',
				'provider'         => 'gh',
				'subject_type'     => 'plugin',
				'subject_identity' => 'ran-booster-github-example/ran-booster-github-example.php',
				'status'           => 'succeeded',
				'operation'        => 'release.check',
				'provenance'       => 'core',
				'correlation'      => str_repeat( 'a', 32 ),
			),
			array(
				'id'               => 9,
				'sort_at'          => '2026-10-12 17:59:00',
				'provider'         => 'gh',
				'subject_type'     => 'theme',
				'subject_identity' => 'example-theme',
				'status'           => 'succeeded',
				'operation'        => 'release.check',
				'provenance'       => 'core',
				'correlation'      => str_repeat( 'b', 32 ),
			),
			array(
				'id'               => 8,
				'sort_at'          => '2026-10-12 17:58:00',
				'provider'         => 'gh',
				'subject_type'     => 'plugin',
				'subject_identity' => 'removed-plugin/removed-plugin.php',
				'status'           => 'succeeded',
				'operation'        => 'release.check',
				'provenance'       => 'core',
				'correlation'      => str_repeat( 'c', 32 ),
			),
			array(
				'id'               => 7,
				'sort_at'          => '2026-10-12 17:57:00',
				'provider'         => 'gh',
				'subject_type'     => 'plugin',
				'subject_identity' => 'ran-booster/ran-booster.php',
				'status'           => 'succeeded',
				'operation'        => 'release.check',
				'provenance'       => 'core',
				'correlation'      => str_repeat( 'd', 32 ),
			),
		);
		$plugins                 = $this->createStub( PluginRepository::class );
		$themes                  = $this->createStub( ThemeRepository::class );
		$plugins->method( 'all_deployment_plugins' )->willReturn(
			array(
				'ran-booster-github-example/ran-booster-github-example.php' => $this->managed_package( 'ran-booster-github-example/ran-booster-github-example.php', 'RAN Booster GitHub Example', 'repository-1' ),
			)
		);
		$themes->method( 'all_deployment_themes' )->willReturn(
			array(
				'example-theme' => $this->managed_package( 'example-theme', 'Example Theme', 'repository-2' ),
			)
		);
		$_GET = array();

		$presenter            = new DeploymentAdminPresenter( attempts: $this->deployment_attempts( $database ), plugins: $plugins, themes: $themes, activity_store: new \RAN\Activity\ActivityStore( $database, 'wp_ran_booster_activity' ) );
		$deployment_activity  = $presenter->activity( array( 'gh' => 'GitHub' ) );
		$troubleshooting_base = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting';
		ob_start();
		require dirname( __DIR__, 3 ) . '/views/attempts/index.php';
		$html = (string) ob_get_clean();

		self::assertSame(
			'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=ran-booster-github-example%2Fran-booster-github-example.php',
			$this->canonical_query_url( $deployment_activity['package_settings_urls']['plugin']['ran-booster-github-example/ran-booster-github-example.php'] )
		);
		self::assertStringContainsString( '>Plugin: RAN Booster GitHub Example</a>', $html );
		self::assertMatchesRegularExpression( '#<td class="ran-booster-attempt-row__package" data-label="Subject">\s*<a href="https://example\.test/wp-admin/admin\.php\?page=ran-booster-plugins&amp;package=ran-booster-github-example(?:/|%2F)ran-booster-github-example\.php">Plugin: RAN Booster GitHub Example</a>\s*</td>#', $html );
		self::assertStringNotContainsString( '>Plugin: ran-booster-github-example/ran-booster-github-example.php<', $html );
		self::assertStringContainsString( '>Theme: Example Theme</a>', $html );
		self::assertStringContainsString( 'page=ran-booster-themes&amp;package=example-theme', $html );
		self::assertMatchesRegularExpression( '#<td class="ran-booster-attempt-row__package" data-label="Subject">\s*Plugin: removed-plugin/removed-plugin\.php\s*</td>#', $html );
		self::assertMatchesRegularExpression( '#<td class="ran-booster-attempt-row__package" data-label="Subject">\s*Plugin: ran-booster/ran-booster\.php\s*</td>#', $html );
		self::assertStringNotContainsString( 'package=removed-plugin/', $html );
		self::assertStringNotContainsString( 'package=removed-plugin%2F', $html );
		self::assertStringNotContainsString( 'package=ran-booster/', $html );
		self::assertStringNotContainsString( 'package=ran-booster%2F', $html );
	}

	public function test_deployment_activity_links_fail_closed_for_ambiguous_or_unavailable_inventory(): void {
		$database       = new DashboardActivityWpdb();
		$database->rows = array( DashboardActivityWpdb::attempt( 1, 'failed' ) );
		$plugins        = $this->createStub( PluginRepository::class );
		$themes         = $this->createStub( ThemeRepository::class );
		$plugins->method( 'all_deployment_plugins' )->willReturn(
			array(
				'plugin/example.php'       => $this->managed_package( 'plugin/example.php', 'Example Plugin', 'repository-1' ),
				'other-example/plugin.php' => $this->managed_package( 'other-example/plugin.php', 'Other Example Plugin', 'repository-2' ),
			)
		);
		$themes->method( 'all_deployment_themes' )->willThrowException( PackageStorageFailure::invalid_provider_identity() );
		$_GET = array(
			'tab'   => 'troubleshooting',
			'panel' => 'activity',
		);

		$data = $this->dashboard(
			$this->throwing_secrets(),
			null,
			null,
			$this->deployment_attempts( $database ),
			$plugins,
			$themes
		)->get_index()['data']['deployment_activity'];

		self::assertFalse( $data['unavailable'] );
		self::assertSame( array(), $data['items'] );
		self::assertArrayNotHasKey( 'example', $data['package_settings_urls']['plugin'] );
		self::assertSame( array(), $data['package_settings_urls']['theme'] );
	}

	public function test_deployment_history_uses_lookahead_without_overlapping_pages(): void {
		$database       = new DashboardActivityWpdb();
		$database->rows = array_map( static fn ( int $id ): array => DashboardActivityWpdb::attempt( $id, 'succeeded' ), range( 1, 26 ) );
		$attempts       = $this->deployment_attempts( $database );
		$_GET           = array(
			'tab'   => 'troubleshooting',
			'panel' => 'activity',
		);

		$first_page = $this->dashboard( $this->throwing_secrets(), null, null, $attempts )->get_index()['data']['deployment_activity'];

		self::assertSame( array(), $first_page['items'] );
		self::assertNull( $first_page['next_cursor'] );

		$_GET['before'] = $first_page['next_cursor'];
		$last_page      = $this->dashboard( $this->throwing_secrets(), null, null, $attempts )->get_index()['data']['deployment_activity'];

		self::assertSame( array(), $last_page['items'] );
		self::assertNull( $last_page['next_cursor'] );
		self::assertTrue( $last_page['has_cursor'] );
	}

	public function test_exhausted_deployment_history_cursor_remains_an_older_page(): void {
		$database       = new DashboardActivityWpdb();
		$database->rows = array( DashboardActivityWpdb::attempt( 1, 'succeeded' ) );
		$_GET           = array(
			'tab'    => 'troubleshooting',
			'panel'  => 'activity',
			'before' => 'v1|' . hash( 'sha256', '' ) . '|2026-07-19 00:00:00|deployment|1',
		);

		$data = $this->dashboard(
			$this->throwing_secrets(),
			null,
			null,
			$this->deployment_attempts( $database )
		)->get_index()['data']['deployment_activity'];

		self::assertSame( array(), $data['items'] );
		self::assertTrue( $data['has_cursor'] );
		self::assertFalse( $data['unavailable'] );
	}

	public function test_malformed_deployment_history_cursor_fails_closed(): void {
		$_GET = array(
			'tab'    => 'troubleshooting',
			'panel'  => 'activity',
			'before' => '01',
		);

		$data = $this->dashboard( $this->throwing_secrets(), null, null, $this->deployment_attempts( new DashboardActivityWpdb() ) )
			->get_index()['data']['deployment_activity'];

		self::assertSame( array(), $data['items'] );
		self::assertTrue( $data['has_cursor'] );
		self::assertTrue( $data['unavailable'] );
	}

	public function test_malformed_activity_identity_does_not_fall_back_to_abroad_list(): void {
		$_GET = array(
			'tab'       => 'troubleshooting',
			'panel'     => 'activity',
			'attempt'   => '01',
			'reference' => str_repeat( 'a', 32 ),
		);

		$data = $this->dashboard( $this->throwing_secrets() )->get_index()['data']['deployment_activity'];

		self::assertSame( 'detail', $data['mode'] );
		self::assertSame( array(), $data['items'] );
		self::assertTrue( $data['unavailable'] );
	}

	public function test_array_activity_identity_does_not_fall_back_to_abroad_list(): void {
		$_GET = array(
			'tab'       => 'troubleshooting',
			'panel'     => 'activity',
			'attempt'   => array( '1' ),
			'reference' => array( str_repeat( 'a', 32 ) ),
		);

		$data = $this->dashboard( $this->throwing_secrets() )->get_index()['data']['deployment_activity'];

		self::assertSame( 'detail', $data['mode'] );
		self::assertSame( array(), $data['items'] );
		self::assertTrue( $data['unavailable'] );
	}
}
