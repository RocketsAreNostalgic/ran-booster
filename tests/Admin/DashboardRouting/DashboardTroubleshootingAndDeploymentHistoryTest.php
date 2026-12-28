<?php
/**
 * Dashboard troubleshooting diagnostics, health check, debug capture, release-check activity fallback, and deployment history pagination tests.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin\DashboardRouting;

use DOMDocument;
use DOMElement;
use DOMXPath;
use PHPUnit\Framework\Attributes\DataProvider;
use RAN\Activity\ActivityStore;
use RAN\Admin\DeploymentAdminPresenter;
use RAN\Admin\GitHubSupplierNotice;
use RAN\Admin\PastReleaseObservation;
use RAN\Deployment\DeploymentPolicy;
use RAN\Deployment\RepositoryBranchCheckEvidenceStore;
use RAN\Logging\BoosterLogger;
use RAN\Logging\TemporaryDebugCapture;
use RAN\ManagedRepository;
use RAN\Package;
use RAN\PackageSource;
use RAN\Plugin;
use RAN\RepositoryProvider\ProviderDiagnosticResult;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\Secrets\SecretsFile;
use RAN\Secrets\SecretsStorageProvisioner;
use RAN\Secrets\SecretsStorageProvisioningResult;
use RAN\Storage\PackageStorageFailure;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\Tests\Activity\ActivityConnection;
use RAN\Tests\Admin\Support\GitHubSupplierState;
use RAN\Tests\RepositoryProvider\Support\ShippedSecretPolicyCatalog;
use RAN\Troubleshooting\LocalTroubleshootingService;
use RAN\Troubleshooting\TroubleshootingService;
use RuntimeException;

final class DashboardTroubleshootingAndDeploymentHistoryTest extends DashboardIndexRoutingTestCase {

	public function test_troubleshooting_results_render_only_in_the_same_dashboard_request(): void {
		$_GET['tab'] = 'troubleshooting';
		$secrets     = new SecretsFile( '/path/that/does/not/exist.php', array(), ShippedSecretPolicyCatalog::create() );
		$local       = $this->createStub( LocalTroubleshootingService::class );
		$local->method( 'diagnose' )->willReturn(
			array(
				'results' => array_map(
					static fn ( string $code ): ProviderDiagnosticResult => new ProviderDiagnosticResult(
						ProviderDiagnosticResult::PASSED,
						'local.' . $code,
						'The local check passed.',
						'No action is required.'
					),
					array( 'one', 'two', 'three', 'four', 'five' )
				),
				'partial' => false,
			)
		);
		$service   = new TroubleshootingService( $local, $this->providers() );
		$dashboard = $this->dashboard( $secrets, $service );

		self::assertFalse( $dashboard->get_index()['data']['troubleshooting']['ran'] );
		$dashboard->post_run_troubleshooting( array( 'provider' => 'gh' ) );
		self::assertTrue( $dashboard->get_index()['data']['troubleshooting']['ran'] );
		self::assertCount( 5, $dashboard->get_index()['data']['troubleshooting']['results'] );
		self::assertFalse( $this->dashboard( $secrets, $service )->get_index()['data']['troubleshooting']['ran'] );
	}

	/** @return iterable<string, array{string}> */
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
		$supplier  = 'unknown' === $state ? null : new GitHubSupplierNotice(
			GitHubSupplierState::apply(
				$providers,
				'bundled' === $state ? ProviderRegistry::GITHUB_BUNDLED : 'supplier-fixture-a',
				'bundled' === $state ? array() : array( 'supplier-fixture-a' )
			)
		);
		$providers->seal();
		$runs  = 0;
		$local = $this->createStub( LocalTroubleshootingService::class );
		$local->method( 'diagnose' )->willReturnCallback(
			static function () use ( &$runs ): array {
				++$runs;
				return array(
					'results' => array( new ProviderDiagnosticResult( ProviderDiagnosticResult::PASSED, 'local.submission_' . $runs, 'Current local result.', 'No action is required.' ) ),
					'partial' => false,
				);
			}
		);
		$service = new TroubleshootingService( $local, $providers );
		$submit  = fn (): \RAN\Tests\Admin\RoutingDashboard => $this->dashboard( $secrets, $service, providers: $providers, github_supplier: $supplier );
		$page    = $this->diagnostics_document( $this->render_diagnostics_page( $submit()->get_index()['data'] ) );
		$this->assert_diagnostics_snapshot( $page, null );

		for ( $submission = 1; $submission <= 6; ++$submission ) {
			$dashboard = $submit();
			$dashboard->post_run_troubleshooting( array( 'provider' => 'gh' ) );
			if ( $submission <= 3 ) {
				unset( $_GET['panel'] );
				$data = $dashboard->get_index()['data'];
				self::assertSame( 'diagnostics', $data['troubleshooting_panel'] );
				$page = $this->diagnostics_document( $this->render_diagnostics_page( $data ) );
			} else {
				$response = $this->diagnostics_document( $dashboard->render_troubleshooting_diagnostics_region() );
				$target   = ( new DOMXPath( $page ) )->query( '//*[@id="ran-booster-troubleshooting-diagnostics-region"]' );
				$node     = false !== $target ? $target->item( 0 ) : null;
				self::assertInstanceOf( DOMElement::class, $node );
				// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM owns parentNode and childNodes.
				$parent = $node->parentNode;
				self::assertNotNull( $parent );
				$body = $response->getElementsByTagName( 'body' )->item( 0 );
				self::assertInstanceOf( DOMElement::class, $body );
				// Apply the complete response, including any accidentally returned siblings.
				// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM owns childNodes.
				foreach ( iterator_to_array( $body->childNodes ) as $child ) {
					$parent->insertBefore( $page->importNode( $child, true ), $node );
				}
				$parent->removeChild( $node );
			}
			$this->assert_diagnostics_snapshot( $page, $submission );
		}
	}

	public function test_installation_health_check_caches_handles_failures_and_skips_unqualified_requests(): void {
		$provisioner = $this->createMock( SecretsStorageProvisioner::class );
		$provisioner->expects( self::once() )->method( 'status' )->willReturn( SecretsStorageProvisioningResult::storage_healthy( '/private/secrets.json', 'manual' ) );
		$dashboard                 = $this->dashboard( $this->throwing_secrets(), secrets_storage: $provisioner );
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_GET                      = array(
			'tab'   => 'troubleshooting',
			'panel' => 'installation',
		);
		self::assertSame( 'unknown', $dashboard->storage_installation_projection()['state'] );
		self::assertSame(
			array( 'healthy', 'healthy' ),
			array( $dashboard->get_index()['data']['troubleshooting']['storage']['state'], $dashboard->get_index()['data']['troubleshooting']['storage']['state'] )
		);

		$failing = $this->createMock( SecretsStorageProvisioner::class );
		$failing->expects( self::once() )->method( 'status' )->willThrowException( new RuntimeException( 'private failure' ) );
		$failed_data = $this->dashboard( $this->throwing_secrets(), secrets_storage: $failing )->get_index()['data'];
		self::assertSame( 'unavailable', $failed_data['troubleshooting']['storage']['state'] );
		self::assertStringNotContainsString( 'private failure', $failed_data['troubleshooting']['storage']['message'] );

		foreach ( array(
			array( 'POST', 'installation', true, true ),
			array( 'GET', 'support-report', true, true ),
			array( 'GET', 'diagnostics', true, true ),
			array( 'GET', 'installation', false, true ),
			array( 'GET', 'installation', true, false ),
		) as list( $method, $panel, $manage, $activate ) ) {
			$skipped = $this->createMock( SecretsStorageProvisioner::class );
			$skipped->expects( self::never() )->method( 'status' );
			$GLOBALS['ran_booster_test_capabilities'] = array(
				'manage_options'   => $manage,
				'activate_plugins' => $activate,
			);
			$_SERVER['REQUEST_METHOD']                = $method;
			$_GET                                     = array(
				'tab'   => 'troubleshooting',
				'panel' => $panel,
			);
			$this->dashboard( $this->throwing_secrets(), secrets_storage: $skipped )->get_index();
		}
	}

	public function test_debug_capture_isolates_installation_check_and_exposes_only_bounded_logging_payload(): void {
		$this->with_temp_debug_capture(
			function ( string $directory, TemporaryDebugCapture $capture ): void {
				// Installation health check must not write to the active debug capture.
				BoosterLogger::configure_capture( $capture );
				try {
					$provisioner = $this->createMock( SecretsStorageProvisioner::class );
					$provisioner->expects( self::once() )->method( 'status' )->willReturn( SecretsStorageProvisioningResult::unsupported( 'test_unavailable', 'Unavailable.' ) );
					$_SERVER['REQUEST_METHOD'] = 'GET';
					$_GET                      = array(
						'tab'   => 'troubleshooting',
						'panel' => 'installation',
					);
					$this->dashboard( $this->throwing_secrets(), secrets_storage: $provisioner )->get_index();
					self::assertSame( array(), $capture->snapshot()['entries'] );
				} finally {
					BoosterLogger::configure_capture( null );
				}

				// Logging panel exposes only its bounded capture payload and redacts configured_path without activate_plugins.
				self::assertTrue( $capture->append( '[ran-booster] safe dashboard event' ) );
				$_GET = array(
					'tab'   => 'troubleshooting',
					'panel' => 'logging',
				);
				$data = $this->dashboard( $this->throwing_secrets(), debug_capture: $capture )->get_index()['data'];
				self::assertSame( 'logging', $data['troubleshooting_panel'] );
				self::assertSame( array(), $data['troubleshooting'] );
				self::assertSame( 'active', $data['debug_capture']['state'] );
				self::assertSame( 'ran-booster-debug.php', $data['debug_capture']['filename'] );
				self::assertSame( $directory . '/ran-booster-debug.php', $data['debug_capture']['configured_path'] );
				self::assertStringContainsString( '[ran-booster] safe dashboard event', $data['debug_capture']['content'] );
				self::assertArrayNotHasKey( 'deployment_activity', $data );

				$GLOBALS['ran_booster_test_capabilities']['activate_plugins'] = false;
				$limited = $this->dashboard( $this->throwing_secrets(), debug_capture: $capture )->get_index()['data'];
				self::assertNull( $limited['debug_capture']['configured_path'] );
				unset( $GLOBALS['ran_booster_test_capabilities']['activate_plugins'] );
			}
		);
	}

	public function test_fixed_troubleshooting_routes_and_activity_payload_isolation(): void {
		$dashboard = $this->dashboard( $this->throwing_secrets() );
		foreach ( array(
			array( null, 'installation' ),
			array( 'installation', 'installation' ),
			array( 'diagnostics', 'diagnostics' ),
			array( 'activity', 'activity' ),
			array( 'logging', 'logging' ),
			array( 'support-report', 'support-report' ),
		) as list( $panel, $expected ) ) {
			$_GET = null === $panel ? array( 'tab' => 'troubleshooting' ) : array(
				'tab'   => 'troubleshooting',
				'panel' => $panel,
			);
			$data = $dashboard->get_index()['data'];
			self::assertSame( $expected, $data['troubleshooting_panel'] );
			if ( 'activity' === $expected ) {
				self::assertSame( array(), $data['troubleshooting'] );
				self::assertTrue( $data['deployment_activity']['unavailable'] );
				self::assertSame( 'list', $data['deployment_activity']['mode'] );
			}
		}
	}

	public function test_package_overview_reads_branch_activity_only_and_release_check_fallback_respects_policy_and_revisions(): void {
		$database       = new DashboardActivityWpdb();
		$database->rows = array( DashboardActivityWpdb::attempt( 1, 'succeeded' ) );
		$branch         = $this->managed_package( 'plugin/branch.php', 'Branch Plugin', 'branch-repository' );
		$release        = $this->managed_package( 'plugin/release.php', 'Release Plugin', 'release-repository', PackageSource::RELEASE_ASSET );
		$overview       = ( new DeploymentAdminPresenter( attempts: $this->deployment_attempts( $database ) ) )->package_activity( array( $branch, $release ), 'plugin' );
		self::assertFalse( $overview['unavailable'] );
		self::assertArrayHasKey( 'plugin/branch.php', $overview['items'] );
		self::assertArrayNotHasKey( 'plugin/release.php', $overview['items'] );

		// 1. Earlier settings revision kept beside empty exact summary for disabled release packages.
		$earlier                     = (object) array(
			'id'      => '7',
			'status'  => 'succeeded',
			'sort_at' => '2026-07-20 10:00:00',
		);
		[ $fallback, $fallback_sql ] = $this->release_check_activity( array( array(), array(), array( $earlier ), array( $earlier ) ) );
		self::assertTrue( $fallback['available'] );
		self::assertNull( $fallback['latest'] );
		self::assertSame( '2026-07-20 10:00:00', $fallback['earlier']['sort_at'] ?? null );
		self::assertSame( '2026-07-20 10:00:00', $fallback['earlier_observation']['sort_at'] ?? null );
		self::assertCount( 4, $fallback_sql );
		self::assertStringContainsString( 'context_key', $fallback_sql[0] );
		self::assertStringContainsString( "effect <> 'none'", $fallback_sql[2] );
		self::assertStringNotContainsString( 'context', $fallback_sql[2] );
		self::assertStringNotContainsString( 'context', $fallback_sql[3] );

		// 2. Enabled release package never reads across settings revisions.
		[ $manual, $manual_sql ] = $this->release_check_activity( array( array(), array(), array() ), DeploymentPolicy::MANUAL );
		self::assertArrayNotHasKey( 'earlier_observation', $manual );
		self::assertCount( 3, $manual_sql );
		self::assertStringNotContainsString( 'context', $manual_sql[2] );
		self::assertStringNotContainsString( "effect <> 'none'", $manual_sql[2] );

		// 3. Unchanged release-check context is current and never reads the fallback.
		$current               = (object) array(
			'id'      => '8',
			'status'  => 'succeeded',
			'sort_at' => '2026-07-21 10:00:00',
		);
		[ $exact, $exact_sql ] = $this->release_check_activity( array( array( $current ), array( $current ) ) );
		self::assertTrue( $exact['available'] );
		self::assertSame( '2026-07-21 10:00:00', $exact['latest']['sort_at'] ?? null );
		self::assertArrayNotHasKey( 'earlier', $exact );
		self::assertArrayNotHasKey( 'earlier_observation', $exact );
		self::assertCount( 2, $exact_sql );

		// 4. Failed fallback read reports unavailable rather than empty history.
		[ $failed ] = $this->release_check_activity( array( array(), array(), array(), false ) );
		self::assertFalse( $failed['available'] );
		self::assertArrayNotHasKey( 'earlier', $failed );
	}

	public function test_a_real_settings_revision_bump_keeps_the_established_release_observation(): void {
		$this->enable_activity_store();
		$package = Plugin::from_wp_array(
			'example/example.php',
			array_fill_keys( array( 'PluginURI', 'Description', 'Author', 'AuthorURI', 'TextDomain', 'DomainPath', 'AuthorName' ), '' ) + array(
				'Name'    => 'Example',
				'Version' => '1.0.0',
				'Network' => false,
				'Title'   => 'Example',
			)
		);
		$package->set_repository( new ManagedRepository( 'gh', 'owner/example', 'repository-1', 'main' ) );
		$package->set_adoption_token( 'gh:repository-1:11111111-1111-4111-8111-111111111111' );
		$package->set_source( PackageSource::RELEASE_ASSET, 1 );
		$package->set_deployment_policy( DeploymentPolicy::DISABLED );
		$evidence = new RepositoryBranchCheckEvidenceStore();
		$before   = $evidence->activity_context( 'plugin', $package, 'release.check' )['context'];

		$package->set_source( PackageSource::RELEASE_ASSET, 2 );
		$after = $evidence->activity_context( 'plugin', $package, 'release.check' )['context'];
		self::assertNotSame( $before, $after );

		$observed                 = (object) array(
			'id'      => '7',
			'status'  => 'succeeded',
			'sort_at' => '2026-07-20 10:00:00',
			'facts'   => '{"relationship":"newer","candidate_version":"1.2.0"}',
		);
		$connection               = new ActivityConnection();
		$connection->read_results = array( array(), array(), array( $observed ), array( $observed ) );
		$presenter                = new DeploymentAdminPresenter( attempts: $this->deployment_attempts( new DashboardActivityWpdb() ), activity_store: new ActivityStore( $connection ) );
		$check                    = $presenter->package_activity( array( $package ), 'plugin' )['items']['example/example.php']['check'] ?? array();

		self::assertContains( $after, $connection->prepared[0]['args'], 'The exact summary reads the new revision context.' );
		self::assertNull( $check['observation'] ?? null );
		self::assertSame(
			array(
				'version' => '1.2.0',
				'at'      => '2026-07-20 10:00:00',
			),
			PastReleaseObservation::from_record( (array) ( $check['earlier_observation'] ?? null ) )
		);
	}

	public function test_deployment_activity_package_urls_link_exact_matches_and_fail_closed_when_ambiguous_or_unavailable(): void {
		$database       = new DashboardActivityWpdb();
		$database->rows = array( DashboardActivityWpdb::attempt( 1, 'failed' ) );
		$_GET           = array(
			'tab'   => 'troubleshooting',
			'panel' => 'activity',
		);

		$exact = $this->dashboard(
			$this->throwing_secrets(),
			deployment_attempts: $this->deployment_attempts( $database ),
			plugins: $this->plugin_repo_stub( array( 'plugin/example.php' => $this->managed_package( 'plugin/example.php', 'Example Plugin', 'repository-1' ) ) ),
			themes: $this->theme_repo_stub( array( 'example-theme' => $this->managed_package( 'example-theme', 'Example Theme', 'repository-2' ) ) )
		)->get_index()['data']['deployment_activity'];

		$plugin_url = 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=plugin%2Fexample.php';
		$theme_url  = 'https://example.test/wp-admin/admin.php?page=ran-booster-themes&package=example-theme';
		self::assertSame( $plugin_url, $this->canonical_query_url( $exact['package_settings_urls']['plugin']['example'] ) );
		self::assertSame( $plugin_url, $this->canonical_query_url( $exact['package_settings_urls']['plugin']['plugin/example.php'] ) );
		self::assertSame( $theme_url, $exact['package_settings_urls']['theme']['example'] );
		self::assertSame( $theme_url, $exact['package_settings_urls']['theme']['example-theme'] );
		self::assertSame( 'Example Plugin', $exact['package_display_names']['plugin']['plugin/example.php'] );
		self::assertSame( 'Example Plugin', $exact['package_display_names']['plugin']['example'] );
		self::assertSame( 'Example Theme', $exact['package_display_names']['theme']['example-theme'] );

		$failing_themes = $this->createStub( ThemeRepository::class );
		$failing_themes->method( 'all_deployment_themes' )->willThrowException( PackageStorageFailure::invalid_provider_identity() );
		$ambiguous = $this->dashboard(
			$this->throwing_secrets(),
			deployment_attempts: $this->deployment_attempts( $database ),
			plugins: $this->plugin_repo_stub(
				array(
					'plugin/example.php'       => $this->managed_package( 'plugin/example.php', 'Example Plugin', 'repository-1' ),
					'other-example/plugin.php' => $this->managed_package( 'other-example/plugin.php', 'Other Example Plugin', 'repository-2' ),
				)
			),
			themes: $failing_themes
		)->get_index()['data']['deployment_activity'];

		self::assertFalse( $ambiguous['unavailable'] );
		self::assertSame( array(), $ambiguous['items'] );
		self::assertArrayNotHasKey( 'example', $ambiguous['package_settings_urls']['plugin'] );
		self::assertSame( array(), $ambiguous['package_settings_urls']['theme'] );
	}

	public function test_activity_release_check_subjects_link_managed_packages_and_fall_back_for_unmanaged_packages(): void {
		$this->enable_activity_store();
		$database                = new DashboardActivityWpdb();
		$specs                   = array(
			array( 10, '18:00:00', 'plugin', 'ran-booster-github-example/ran-booster-github-example.php', 'a' ),
			array( 9, '17:59:00', 'theme', 'example-theme', 'b' ),
			array( 8, '17:58:00', 'plugin', 'removed-plugin/removed-plugin.php', 'c' ),
			array( 7, '17:57:00', 'plugin', 'ran-booster/ran-booster.php', 'd' ),
		);
		$database->activity_rows = array_map(
			static fn ( array $row ): array => array(
				'id'               => $row[0],
				'sort_at'          => '2026-10-12 ' . $row[1],
				'provider'         => 'gh',
				'subject_type'     => $row[2],
				'subject_identity' => $row[3],
				'status'           => 'succeeded',
				'operation'        => 'release.check',
				'provenance'       => 'core',
				'correlation'      => str_repeat( $row[4], 32 ),
			),
			$specs
		);
		$plugins                 = $this->plugin_repo_stub(
			array(
				'ran-booster-github-example/ran-booster-github-example.php' => $this->managed_package( 'ran-booster-github-example/ran-booster-github-example.php', 'RAN Booster GitHub Example', 'repository-1' ),
			)
		);
		$themes                  = $this->theme_repo_stub(
			array( 'example-theme' => $this->managed_package( 'example-theme', 'Example Theme', 'repository-2' ) )
		);
		$_GET                    = array();

		$presenter            = new DeploymentAdminPresenter( attempts: $this->deployment_attempts( $database ), plugins: $plugins, themes: $themes, activity_store: new ActivityStore( $database, 'wp_ran_booster_activity' ) );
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
		foreach ( array( 'package=removed-plugin/', 'package=removed-plugin%2F', 'package=ran-booster/', 'package=ran-booster%2F' ) as $forbidden ) {
			self::assertStringNotContainsString( $forbidden, $html );
		}
	}

	/**
	 * @param array<string, mixed> $query
	 */
	#[DataProvider( 'deployment_history_query_cases' )]
	public function test_deployment_history_pagination_cursors_and_malformed_identities(
		int $row_count,
		array $query,
		string $expected_mode,
		?bool $expected_has_cursor,
		?bool $expected_unavailable
	): void {
		$database       = new DashboardActivityWpdb();
		$database->rows = 0 === $row_count ? array() : array_map( static fn ( int $id ): array => DashboardActivityWpdb::attempt( $id, 'succeeded' ), range( 1, $row_count ) );
		$_GET           = array(
			'tab'   => 'troubleshooting',
			'panel' => 'activity',
		) + $query;

		$attempts = $row_count >= 0 ? $this->deployment_attempts( $database ) : null;
		$data     = $this->dashboard( $this->throwing_secrets(), deployment_attempts: $attempts )->get_index()['data']['deployment_activity'];

		self::assertSame( $expected_mode, $data['mode'] );
		self::assertSame( array(), $data['items'] );
		if ( 'list' === $expected_mode ) {
			self::assertNull( $data['next_cursor'] );
		}
		if ( null !== $expected_has_cursor ) {
			self::assertSame( $expected_has_cursor, $data['has_cursor'] );
		}
		if ( null !== $expected_unavailable ) {
			self::assertSame( $expected_unavailable, $data['unavailable'] );
		}
	}

	/** @return iterable<string, array{int, array<string, mixed>, string, ?bool, ?bool}> */
	public static function deployment_history_query_cases(): iterable {
		yield 'short history has no older page' => array( 9, array(), 'list', false, false );
		yield 'lookahead first page' => array( 26, array(), 'list', false, false );
		yield 'lookahead null cursor' => array( 26, array( 'before' => null ), 'list', true, true );
		yield 'exhausted cursor remains older page' => array( 1, array( 'before' => 'v1|' . hash( 'sha256', '' ) . '|2026-07-19 00:00:00|deployment|1' ), 'list', true, false );
		yield 'malformed cursor fails closed' => array( 0, array( 'before' => '01' ), 'list', true, true );
		yield 'malformed activity identity stays detail unavailable' => array(
			-1,
			array(
				'attempt'   => '01',
				'reference' => str_repeat( 'a', 32 ),
			),
			'detail',
			null,
			true,
		);
		yield 'array activity identity stays detail unavailable' => array(
			-1,
			array(
				'attempt'   => array( '1' ),
				'reference' => array( str_repeat( 'a', 32 ) ),
			),
			'detail',
			null,
			true,
		);
	}

	public function test_activity_positive_integer_parsing_enforces_canonical_bounds_without_warnings(): void {
		$row            = DashboardActivityWpdb::attempt( PHP_INT_MAX, 'succeeded' );
		$reference      = (string) $row['correlation_id'];
		$database       = new DashboardActivityWpdb();
		$database->rows = array( $row );
		$attempts       = $this->deployment_attempts( $database );
		$warnings       = array();
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Assert overflowing activity IDs emit zero PHP runtime warnings even without --fail-on-warning.
		set_error_handler(
			static function ( int $severity, string $message ) use ( &$warnings ): bool {
				$warnings[] = $severity . ':' . $message;
				return true;
			}
		);
		try {
			$_GET  = array(
				'attempt'   => (string) PHP_INT_MAX,
				'reference' => $reference,
			);
			$valid = ( new DeploymentAdminPresenter( attempts: $attempts ) )->activity();
			self::assertSame( 'detail', $valid['mode'] );
			self::assertInstanceOf( \RAN\Deployment\DeploymentAttempt::class, $valid['detail'] );
			self::assertSame( PHP_INT_MAX, $valid['detail']->get_id() );

			foreach ( array( '9223372036854775808', '9999999999999999999', '0', '00', '01', ' 5 ', '+5', '-0' ) as $invalid_id ) {
				$_GET   = array(
					'attempt'   => $invalid_id,
					'reference' => $reference,
				);
				$detail = ( new DeploymentAdminPresenter( attempts: $attempts ) )->activity();
				self::assertSame( 'detail', $detail['mode'], $invalid_id );
				self::assertArrayNotHasKey( 'detail', $detail, $invalid_id );

				$_GET = array(
					'before' => 'v1|' . hash( 'sha256', '' ) . '|2026-07-19 00:00:00|activity|' . $invalid_id,
				);
				$list = ( new DeploymentAdminPresenter( attempts: $attempts ) )->activity();
				self::assertSame( 'list', $list['mode'], $invalid_id );
				self::assertTrue( $list['unavailable'], $invalid_id );
			}
		} finally {
			restore_error_handler();
		}
		self::assertSame( array(), $warnings );
	}

	/** @param array<string, mixed> $data */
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

	private function diagnostics_document( string $html ): DOMDocument {
		$document = new DOMDocument();
		$previous = libxml_use_internal_errors( true );
		try {
			self::assertTrue( $document->loadHTML( '<!doctype html><html><body>' . $html . '</body></html>' ) );
		} finally {
			libxml_clear_errors();
			libxml_use_internal_errors( $previous );
		}
		return $document;
	}

	private function assert_diagnostics_snapshot( DOMDocument $page, ?int $submission ): void {
		$xpath  = new DOMXPath( $page );
		$counts = array(
			'//*[@id="ran-booster-troubleshooting-diagnostics-region"]' => 1.0,
			'//h3[normalize-space(.)="Run diagnostics"]' => 1.0,
			'//form[@hx-target="#ran-booster-troubleshooting-diagnostics-region"]' => 1.0,
			'//*[@id="ran-booster-installation-details" or @id="ran-booster-troubleshooting-report"]' => 0.0,
			'//*[@id="ran-booster-troubleshooting-results"]' => null === $submission ? 0.0 : 1.0,
			'//*[@id="ran-booster-troubleshooting-diagnostics-region"]//*[@data-ran-booster-card="troubleshooting"]' => null === $submission ? 1.0 : 2.0,
			'//*[@id="ran-booster-troubleshooting-diagnostics-region"]//div[contains(@class, "ran-booster-troubleshooting__results-card")]//*[@id="ran-booster-troubleshooting-results"]' => null === $submission ? 0.0 : 1.0,
		);
		foreach ( $counts as $query => $expected ) {
			self::assertSame( $expected, $xpath->evaluate( 'count(' . $query . ')' ), $query );
		}
		if ( null !== $submission ) {
			$results = $xpath->query( '//*[@id="ran-booster-troubleshooting-results"]' );
			$node    = false !== $results ? $results->item( 0 ) : null;
			self::assertInstanceOf( DOMElement::class, $node );
			// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM owns textContent.
			self::assertStringContainsString( 'local.submission_' . $submission, $node->textContent );
			if ( $submission > 1 ) {
				// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM owns textContent.
				self::assertStringNotContainsString( 'local.submission_' . ( $submission - 1 ), $page->textContent );
			}
		}
	}

	private function enable_activity_store(): void {
		require_once dirname( __DIR__, 2 ) . '/Activity/ActivityWordPressFunctions.php';
		require_once dirname( __DIR__, 2 ) . '/Activity/ActivityConnection.php';
		$GLOBALS['ran_booster_activity_options'][ ActivityStore::VERSION_OPTION ]     = ActivityStore::SCHEMA_VERSION;
		$GLOBALS['ran_booster_storage_test_options'][ ActivityStore::VERSION_OPTION ] = ActivityStore::SCHEMA_VERSION;
	}

	/**
	 * @param list<mixed> $reads Scripted activity reads in the order the presenter issues them.
	 * @return array{0: array<string, mixed>, 1: list<string>}
	 */
	private function release_check_activity( array $reads, DeploymentPolicy $policy = DeploymentPolicy::DISABLED ): array {
		$this->enable_activity_store();
		$connection               = new ActivityConnection();
		$connection->read_results = $reads;
		$package                  = $this->managed_package( 'example/example.php', 'Example Plugin', 'repository-1', PackageSource::RELEASE_ASSET, policy: $policy );
		$presenter                = new DeploymentAdminPresenter( attempts: $this->deployment_attempts( new DashboardActivityWpdb() ), activity_store: new ActivityStore( $connection ) );
		$activity                 = $presenter->package_activity( array( $package ), 'plugin' );

		return array( $activity['items']['example/example.php']['check'] ?? array(), $connection->queries );
	}

	/** @param array<string, Package> $packages */
	private function plugin_repo_stub( array $packages ): PluginRepository {
		$stub = $this->createStub( PluginRepository::class );
		$stub->method( 'all_deployment_plugins' )->willReturn( $packages );
		return $stub;
	}

	/** @param array<string, Package> $packages */
	private function theme_repo_stub( array $packages ): ThemeRepository {
		$stub = $this->createStub( ThemeRepository::class );
		$stub->method( 'all_deployment_themes' )->willReturn( $packages );
		return $stub;
	}

	/** @param callable(string, TemporaryDebugCapture): void $callback */
	private function with_temp_debug_capture( callable $callback ): void {
		$directory = sys_get_temp_dir() . '/ran-booster-dashboard-capture-' . bin2hex( random_bytes( 6 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Disposable capture fixture.
		self::assertTrue( mkdir( $directory, 0700 ) );
		$capture = new TemporaryDebugCapture( $directory . '/secrets.json' );
		try {
			$capture->start();
			$callback( $directory, $capture );
		} finally {
			$capture->delete();
			foreach ( array( $directory . '/ran-booster-debug.php.lock', $directory . '/ran-booster-debug.php' ) as $path ) {
				if ( is_file( $path ) || is_link( $path ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Disposable capture fixture cleanup.
					unlink( $path );
				}
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Disposable capture fixture cleanup.
			rmdir( $directory );
		}
	}
}
