<?php
/**
 * Dashboard shared activity store queries, package/site filters, cursors, attempt details, and needs-attention contention tests.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin\DashboardRouting;

use DateTimeImmutable;
use RAN\Activity\ActivityStore;
use RAN\Admin\DeploymentAdminPresenter;
use RAN\Deployment\DeploymentAttemptRepository;
use RAN\Deployment\DeploymentCoordinator;
use RAN\Deployment\DeploymentOutcome;
use RAN\Deployment\DeploymentRequest;
use RAN\PackageOperation;
use RAN\PackageOperationService;
use RAN\PackageRemoval\PackageRemovalGateway;
use RAN\PackageRemoval\PackageRemovalService;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\Tests\Deployment\AttemptRepositoryDatabase;
use RAN\WordPress\WordPressUpdaterLock;

final class DashboardSharedActivityRouteTest extends DashboardIndexRoutingTestCase {

	public function test_invalid_activity_queries_with_available_storage_never_read_history_or_write(): void {
		$ref      = str_repeat( 'a', 32 );
		$overflow = (string) PHP_INT_MAX . '0';
		$pair     = static fn ( mixed $attempt, mixed $reference ): array => array(
			'attempt'   => $attempt,
			'reference' => $reference,
		);
		$cases    = array_merge(
			array(
				$pair( '01', $ref ),
				array( 'attempt' => '1' ),
				array( 'reference' => $ref ),
				$pair( array( '1' ), $ref ),
				$pair( '1', array( $ref ) ),
				$pair( $overflow, $ref ),
				$pair( '1', strtoupper( $ref ) ),
				$pair( '1', $ref . 'a' ),
				$pair( null, $ref ),
			),
			array_map( static fn ( mixed $before ): array => array( 'before' => $before ), array( '01', array( '1' ), $overflow, '', null ) )
		);
		foreach ( $cases as $query ) {
			$database       = new DashboardActivityWpdb();
			$database->rows = array( DashboardActivityWpdb::attempt( 1, 'succeeded' ) );
			$presenter      = new DeploymentAdminPresenter( attempts: $this->deployment_attempts( $database ), activity_store: $this->empty_activity_store() );
			$_GET           = $query;
			$data           = $presenter->activity();
			$is_cursor      = array_key_exists( 'before', $query );
			self::assertSame( $is_cursor ? 'list' : 'detail', $data['mode'] );
			self::assertSame( array(), $data['items'] );
			self::assertSame( $is_cursor, $data['unavailable'] );
			self::assertSame( $is_cursor, $data['has_cursor'] );
			self::assertArrayNotHasKey( 'detail', $data );
			self::assertSame( array(), $database->reads );
			self::assertSame( 0, $database->writes );
		}
		// The same available repository must really service a valid passive history query.
		$_GET = array();
		$data = $presenter->activity();
		self::assertSame( array(), $data['items'] );
		self::assertSame( array(), $database->reads );
		self::assertSame( 0, $database->writes );
	}

	public function test_shared_activity_page_uses_the_activity_store_and_bounds_the_page(): void {
		$GLOBALS['ran_booster_storage_test_options'][ ActivityStore::VERSION_OPTION ] = ActivityStore::SCHEMA_VERSION;
		$database       = new DashboardActivityWpdb();
		$database->rows = array( DashboardActivityWpdb::attempt( 1, 'succeeded' ), DashboardActivityWpdb::attempt( 2, 'failed' ) );
		$time           = (string) $database->rows[0]['created_at'];
		foreach ( range( 26, 1 ) as $id ) {
			$database->activity_rows[] = self::activity_row(
				$id,
				array(
					'sort_at' => $time,
					'status'  => 'failed',
				)
			);
		}
		$requested_ref = str_repeat( 'r', 255 );
		$facts         = wp_json_encode(
			array(
				'deployment_attempt_id'    => 42,
				'deployment_package_slug'  => 'example',
				'deployment_source'        => 'webhook',
				'deployment_state'         => 'running',
				'deployment_requested_ref' => $requested_ref,
				'deployment_resolved_at'   => '2026-10-12 18:00:00',
				'deployment_resolved_by'   => 7,
			)
		);
		self::assertIsString( $facts );
		$database->activity_rows[0]['facts'] = $facts;
		$plugins                             = self::createConfiguredStub(
			PluginRepository::class,
			array( 'all_deployment_plugins' => array( 'example/example.php' => $this->managed_package( 'example/example.php', 'Example Plugin', 'repository-1' ) ) )
		);
		$presenter                           = $this->activity_presenter( $database, $plugins );
		$page                                = $presenter->activity();

		self::assertFalse( $page['unavailable'] );
		self::assertCount( 25, $page['items'] );
		self::assertSame( 'deployment', $page['items'][0]['record_source'] );
		self::assertSame( 42, $page['items'][0]['id'] );
		self::assertSame( 'example', $page['items'][0]['package_slug'] );
		self::assertSame( 'example/example.php', $page['items'][0]['subject_identity'] );
		self::assertSame( 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=example%2Fexample.php', $this->canonical_query_url( $page['package_settings_urls']['plugin']['example'] ) );
		self::assertSame( 'GitHub · Plugin: Example Plugin (example/example.php)', $page['filter_options']['packages'][0]['label'] );
		self::assertSame( 'webhook', $page['items'][0]['source'] );
		self::assertSame( 'running', $page['items'][0]['state'] );
		self::assertSame( $requested_ref, $page['items'][0]['requested_ref'] );
		self::assertSame( '2026-10-12 18:00:00', $page['items'][0]['resolved_at'] );
		self::assertSame( 7, $page['items'][0]['resolved_by'] );
		self::assertSame( hash( 'sha256', '' ), $page['activity_filter_key'] );
		self::assertSame( 'v1|' . hash( 'sha256', '' ) . '|' . $time . '|activity|2', $page['next_cursor'] );
		self::assertStringNotContainsString( 'package_type IN', implode( "\n", $database->reads ) );

		$_GET  = array( 'before' => $page['next_cursor'] );
		$older = $presenter->activity();
		self::assertFalse( $older['unavailable'] );
		self::assertSame( $page['activity_filter_key'], $older['activity_filter_key'] );
		self::assertSame( array( 1 ), array_column( $older['items'], 'id' ) );
		self::assertNull( $older['next_cursor'] );

		foreach ( array(
			'activity_provider'         => 'bb',
			'activity_subject_identity' => 'example/other.php',
		) as $key => $value ) {
			$_GET            = array(
				'before' => $page['next_cursor'],
				$key     => $value,
			);
			$database->reads = array();
			$reset           = $presenter->activity();
			self::assertFalse( $reset['unavailable'] );
			self::assertFalse( $reset['has_cursor'] );
			self::assertStringNotContainsString( 'sort_at <', implode( "\n", $database->reads ) );
			self::assertStringNotContainsString( 'created_at <', implode( "\n", $database->reads ) );
		}
		$_GET = array( 'before' => str_replace( 'v1|', 'v2|', $page['next_cursor'] ) );
		self::assertTrue( $presenter->activity()['unavailable'] );
		self::assertSame( 0, $database->writes );
		unset( $GLOBALS['ran_booster_storage_test_options'][ ActivityStore::VERSION_OPTION ] );
	}

	public function test_activity_history_filters_the_exact_installed_plugin_identifier(): void {
		$database = new DashboardActivityWpdb();
		foreach ( array( 'example/first.php', 'example/second.php', 'example/Second.php' ) as $index => $identifier ) {
			$database->activity_rows[] = self::activity_row( $index + 1, array( 'subject_identity' => $identifier ) );
		}
		$_GET  = array( 'activity_package' => wp_json_encode( array( 'gh', 'plugin', 'example/second.php' ) ) );
		$page  = $this->activity_presenter( $database )->activity();
		$reads = implode( "\n", $database->reads );

		self::assertFalse( $page['unavailable'] );
		self::assertCount( 1, $page['items'] );
		self::assertSame( 'example/second.php', $page['items'][0]['subject_identity'] );
		self::assertStringContainsString( "CAST(subject_identity AS BINARY) = CAST('example/second.php' AS BINARY)", $reads );
		self::assertStringContainsString( 'SELECT DISTINCT CAST(provider AS BINARY) AS provider', $reads );
		self::assertStringContainsString( 'SELECT DISTINCT CAST(provider AS BINARY) AS provider, CAST(subject_type AS BINARY) AS subject_type, CAST(subject_identity AS BINARY) AS subject_identity', $reads );
		self::assertStringNotContainsString( 'SELECT * FROM wp_ran_booster_activity WHERE', implode( "\n", array_slice( $database->reads, 0, 2 ) ) );
		self::assertStringNotContainsString( 'package_type IN', $reads );
	}

	public function test_site_rows_offer_non_package_events_and_show_only_without_a_provider_filter(): void {
		$database                  = new DashboardActivityWpdb();
		$database->activity_rows[] = self::activity_row(
			1,
			array(
				'provider'         => '',
				'subject_type'     => 'site',
				'subject_identity' => 'site',
				'operation'        => 'blueprint.export',
			)
		);
		$presenter                 = $this->activity_presenter( $database );
		$page                      = $presenter->activity( array( 'gh' => 'GitHub' ) );
		self::assertSame(
			array(
				array(
					'value' => DeploymentAdminPresenter::CORE_SYSTEM_PROVIDER_FILTER,
					'label' => 'Booster Core (system activity)',
				),
			),
			$page['filter_options']['providers']
		);
		self::assertSame( array( 'Non-package events' ), array_column( $page['filter_options']['packages'], 'label' ) );

		$database->activity_rows[] = self::activity_row(
			2,
			array(
				'correlation' => str_repeat( 'b', 32 ),
				'operation'   => 'release.check',
			)
		);
		$database->activity_rows[] = self::activity_row(
			3,
			array(
				'provider'         => 'core',
				'subject_identity' => 'custom/custom.php',
				'correlation'      => str_repeat( 'c', 32 ),
				'operation'        => 'package.adopt',
			)
		);
		$labels                    = array(
			'gh'   => 'GitHub',
			'core' => 'Custom Core Provider',
		);
		$page                      = $presenter->activity( $labels );
		self::assertSame( array( 'GitHub', 'Custom Core Provider', 'Booster Core (system activity)' ), array_column( $page['filter_options']['providers'], 'label' ) );
		self::assertSame( array( 'blueprint.export', 'release.check', 'package.adopt' ), array_column( $page['items'], 'operation' ) );

		$_GET = array( 'activity_package' => 'non-package' );
		self::assertSame( array( 'blueprint.export' ), array_column( $presenter->activity( $labels )['items'], 'operation' ) );
		$_GET = array( 'activity_provider' => 'gh' );
		self::assertSame( array( 'release.check' ), array_column( $presenter->activity( $labels )['items'], 'operation' ) );
		$_GET = array( 'activity_provider' => DeploymentAdminPresenter::CORE_SYSTEM_PROVIDER_FILTER );
		$core = $presenter->activity( $labels );
		self::assertSame( array( 'blueprint.export' ), array_column( $core['items'], 'operation' ) );
		self::assertSame( DeploymentAdminPresenter::CORE_SYSTEM_PROVIDER_FILTER, $core['filter_state']['provider'] );
		self::assertSame( array( 'Non-package events' ), array_column( $core['filter_options']['packages'], 'label' ) );
		$_GET = array( 'activity_provider' => 'core' );
		self::assertSame( array( 'package.adopt' ), array_column( $presenter->activity( $labels )['items'], 'operation' ) );
		$_GET = array();
	}

	public function test_activity_filter_choices_are_exact_retained_tuples_and_reset_stale_controls(): void {
		$database = new DashboardActivityWpdb();
		$tuples   = array(
			array( 'gh', 'plugin', 'same/package.php', 'repository.check' ),
			array( 'gh', 'plugin', 'same/Package.php', 'repository.check' ),
			array( 'bb', 'theme', 'same/package.php', 'repository.check' ),
			array( 'bb', 'repository', 'org/example', 'repository.check' ),
			array( 'bb', 'provider', 'bb', 'credential.validate' ),
			array( 'bb', 'provider', 'bb', 'diagnostics.run' ),
		);
		foreach ( $tuples as $index => list( $provider, $subject_type, $subject_identity, $operation ) ) {
			$database->activity_rows[] = self::activity_row(
				$index + 1,
				array(
					'provider'         => $provider,
					'subject_type'     => $subject_type,
					'subject_identity' => $subject_identity,
					'operation'        => $operation,
				)
			);
		}
		$presenter = $this->activity_presenter( $database );
		$page      = $presenter->activity(
			array(
				'gh' => 'GitHub',
				'bb' => 'Bitbucket',
			)
		);
		self::assertSame( array( 'GitHub', 'Bitbucket' ), array_column( $page['filter_options']['providers'], 'label' ) );
		self::assertCount( 4, $page['filter_options']['packages'] );
		self::assertSame( 'Non-package events', $page['filter_options']['packages'][0]['label'] );
		self::assertSame( 'GitHub · Plugin: same/package.php', $page['filter_options']['packages'][1]['label'] );
		self::assertSame( array( 'same/package.php', 'same/Package.php', 'same/package.php', 'org/example', 'bb', 'bb' ), array_column( $page['items'], 'subject_identity' ) );
		self::assertSame( array( 'credential.validate', 'diagnostics.run' ), array_slice( array_column( $page['items'], 'operation' ), 4 ) );
		self::assertStringContainsString( 'SELECT CAST(provider AS BINARY) AS provider, MAX(CASE WHEN CAST(subject_type AS BINARY) IN', $database->reads[0] );
		self::assertStringNotContainsString( 'SELECT *', $database->reads[0] );

		$_GET = array( 'activity_package' => wp_json_encode( array( 'gh', 'plugin', 'same/Package.php' ) ) );
		$page = $presenter->activity();
		self::assertSame( 'gh', $page['filters']['provider'] );
		self::assertSame( 'plugin', $page['filters']['subject_type'] );
		self::assertSame( 'same/Package.php', $page['filters']['subject_identity'] );
		self::assertSame( array( 'same/Package.php' ), array_column( $page['items'], 'subject_identity' ) );

		$_GET = array(
			'activity_provider' => 'bb',
			'activity_package'  => wp_json_encode( array( 'gh', 'plugin', 'same/package.php' ) ),
			'before'            => 'v1|' . hash( 'sha256', '' ) . '|2026-10-12 17:00:00|activity|1',
		);
		$page = $presenter->activity();
		self::assertSame( array( 'provider' => 'bb' ), $page['filters'] );
		self::assertSame( '', $page['filter_state']['package'] );
		self::assertFalse( $page['has_cursor'] );
		self::assertStringContainsString( 'does not match', (string) $page['filter_notice'] );
		self::assertCount( 2, $page['filter_options']['packages'] );

		$_GET = array(
			'activity_provider' => 'bb',
			'activity_package'  => 'non-package',
			'before'            => 'v1|' . str_repeat( 'a', 64 ) . '|2026-10-12 17:00:00|activity|1',
		);
		$page = $presenter->activity();
		self::assertSame(
			array(
				'non_package' => '1',
				'provider'    => 'bb',
			),
			$page['filters']
		);
		self::assertSame( array( 'org/example', 'bb', 'bb' ), array_column( $page['items'], 'subject_identity' ) );
		self::assertFalse( $page['has_cursor'] );

		$_GET = array( 'activity_package' => 'non-package' );
		$page = $presenter->activity();
		self::assertSame( array( 'non_package' => '1' ), $page['filters'] );
		self::assertSame( array( 'org/example', 'bb', 'bb' ), array_column( $page['items'], 'subject_identity' ) );

		$_GET = array(
			'activity_provider' => 'gh',
			'activity_package'  => 'non-package',
			'before'            => 'v1|' . str_repeat( 'b', 64 ) . '|2026-10-12 17:00:00|activity|1',
		);
		$page = $presenter->activity();
		self::assertSame( array( 'provider' => 'gh' ), $page['filters'] );
		self::assertSame( '', $page['filter_state']['package'] );
		self::assertFalse( $page['has_cursor'] );
		self::assertStringContainsString( 'no longer available', (string) $page['filter_notice'] );

		$_GET = array( 'activity_package' => array( 'malformed' ) );
		$page = $presenter->activity();
		self::assertSame( array(), $page['filters'] );
		self::assertStringContainsString( 'cleared', (string) $page['filter_notice'] );

		foreach ( array( 'activity_subject_type', 'activity_subject_identity', 'activity_operation', 'activity_outcome' ) as $legacy ) {
			$_GET = array( $legacy => 'ignored' );
			$page = $presenter->activity();
			self::assertSame( array(), $page['filters'] );
			self::assertStringContainsString( 'Older activity filters were cleared', (string) $page['filter_notice'] );
		}
	}

	public function test_activity_filtered_to_a_package_with_zero_retained_rows_never_falls_through_to_other_packages(): void {
		$database                  = new DashboardActivityWpdb();
		$database->activity_rows[] = self::activity_row(
			1,
			array(
				'subject_identity' => 'other/plugin.php',
				'operation'        => 'branch.check',
			)
		);
		$plugins                   = self::createConfiguredStub(
			PluginRepository::class,
			array( 'all_deployment_plugins' => array( 'quiet/quiet.php' => $this->managed_package( 'quiet/quiet.php', 'Quiet Plugin', 'R_quiet', repository: 'org/quiet' ) ) )
		);
		$themes                    = self::createConfiguredStub( ThemeRepository::class, array( 'all_deployment_themes' => array() ) );
		$presenter                 = $this->activity_presenter( $database, $plugins, $themes );

		$quiet_filter = (string) wp_json_encode( array( 'gh', 'plugin', 'quiet/quiet.php' ) );
		$_GET         = array( 'activity_package' => $quiet_filter );
		$managed_page = $presenter->activity( array( 'gh' => 'GitHub' ) );
		self::assertFalse( $managed_page['unavailable'] );
		self::assertSame( array(), $managed_page['items'] );
		self::assertSame(
			array(
				'provider'         => 'gh',
				'subject_identity' => 'quiet/quiet.php',
				'subject_type'     => 'plugin',
			),
			$managed_page['filters']
		);
		self::assertSame( $quiet_filter, $managed_page['filter_state']['package'] );
		self::assertContains( $quiet_filter, array_column( $managed_page['filter_options']['packages'], 'value' ) );
		self::assertStringContainsString( 'No activity has been recorded for this package yet.', (string) $managed_page['filter_notice'] );
		self::assertStringNotContainsString( 'no longer available in retained activity', (string) $managed_page['filter_notice'] );

		$labels         = array(
			'gh' => 'GitHub',
			'bb' => 'Bitbucket',
		);
		$unknown_filter = (string) wp_json_encode( array( 'bb', 'theme', 'removed-theme' ) );
		$_GET           = array(
			'activity_provider' => 'bb',
			'activity_package'  => $unknown_filter,
		);
		$unknown_page   = $presenter->activity( $labels );
		self::assertSame( array(), $unknown_page['items'] );
		self::assertSame( 'removed-theme', $unknown_page['filters']['subject_identity'] );
		self::assertSame( $unknown_filter, $unknown_page['filter_state']['package'] );
		self::assertStringContainsString( 'No retained activity was found for that Activity subject.', (string) $unknown_page['filter_notice'] );

		foreach ( array(
			array( 'INVALID_PROVIDER', 'plugin', 'quiet/quiet.php' ),
			array( 'overview', 'plugin', 'quiet/quiet.php' ),
			array( 'gh', 'plugin', 'Not a plugin file!' ),
			array( 'gh', 'plugin', '../escape/plugin.php' ),
			array( 'bb', 'theme', '../escape' ),
			array( 'bb', 'theme', 'Arbitrary Theme Label' ),
		) as $malformed_subject ) {
			$malformed_filter = (string) wp_json_encode( $malformed_subject );
			$_GET             = array( 'activity_package' => $malformed_filter );
			$rejected_page    = $presenter->activity( $labels );
			self::assertSame( '', $rejected_page['filter_state']['package'], $malformed_filter );
			self::assertNotContains( $malformed_filter, array_column( $rejected_page['filter_options']['packages'], 'value' ), $malformed_filter );
			self::assertSame( 'That Activity subject is no longer available in retained activity.', $rejected_page['filter_notice'], $malformed_filter );
		}
		$_GET = array();
	}

	public function test_non_package_subject_keeps_a_matching_cursor_and_resets_when_changed(): void {
		$database = new DashboardActivityWpdb();
		foreach ( range( 26, 1 ) as $id ) {
			$database->activity_rows[] = self::activity_row(
				$id,
				array(
					'provider'         => 'bb',
					'subject_type'     => 'provider',
					'subject_identity' => 'bb',
					'correlation'      => str_repeat( 'b', 32 ),
					'operation'        => 0 === $id % 2 ? 'credential.validate' : 'diagnostics.run',
				)
			);
		}
		$database->activity_rows[] = self::activity_row(
			27,
			array(
				'provider'    => 'bb',
				'correlation' => str_repeat( 'c', 32 ),
			)
		);
		$presenter                 = $this->activity_presenter( $database );

		$_GET  = array( 'activity_package' => 'non-package' );
		$first = $presenter->activity();
		self::assertCount( 25, $first['items'] );
		self::assertNotNull( $first['next_cursor'] );
		self::assertContains( 'credential.validate', array_column( $first['items'], 'operation' ) );
		self::assertContains( 'diagnostics.run', array_column( $first['items'], 'operation' ) );

		$_GET  = array(
			'activity_package' => 'non-package',
			'before'           => $first['next_cursor'],
		);
		$older = $presenter->activity();
		self::assertFalse( $older['unavailable'] );
		self::assertTrue( $older['has_cursor'] );
		self::assertSame( array( 'bb' ), array_column( $older['items'], 'subject_identity' ) );

		$_GET    = array(
			'activity_package' => wp_json_encode( array( 'bb', 'plugin', 'example/example.php' ) ),
			'before'           => $first['next_cursor'],
		);
		$changed = $presenter->activity();
		self::assertFalse( $changed['unavailable'] );
		self::assertFalse( $changed['has_cursor'] );
		self::assertSame( array( 'example/example.php' ), array_column( $changed['items'], 'subject_identity' ) );
	}

	public function test_activity_id_filter_normalizes_valid_hex_rejects_malformed_input_and_preserves_prg_query(): void {
		$first_ref                 = str_repeat( 'a', 32 );
		$second_ref                = str_repeat( 'b', 32 );
		$missing                   = str_repeat( 'c', 32 );
		$database                  = new DashboardActivityWpdb();
		$database->activity_rows[] = self::activity_row(
			1,
			array(
				'correlation'      => $first_ref,
				'subject_identity' => 'alpha/alpha.php',
			)
		);
		$database->activity_rows[] = self::activity_row(
			2,
			array(
				'correlation'      => $second_ref,
				'subject_identity' => 'beta/beta.php',
			)
		);
		$presenter                 = $this->activity_presenter( $database );

		// Valid Activity ID (trimmed & uppercased) filters to the exact correlation row and keys cursors.
		$_GET     = array( 'activity_id' => '  ' . strtoupper( $second_ref ) . '  ' );
		$filtered = $presenter->activity();
		self::assertFalse( $filtered['unavailable'] );
		self::assertNull( $filtered['filter_notice'] );
		self::assertSame( array( 'correlation' => $second_ref ), $filtered['filters'] );
		self::assertSame( $second_ref, $filtered['filter_state']['activity_id'] );
		self::assertSame( array( 'beta/beta.php' ), array_column( $filtered['items'], 'subject_identity' ) );
		self::assertSame(
			hash( 'sha256', http_build_query( array( 'correlation' => $second_ref ), '', '&', PHP_QUERY_RFC3986 ) ),
			$filtered['activity_filter_key']
		);
		self::assertSame( array( 'activity_id' => $second_ref ), DeploymentAdminPresenter::validated_activity_list_query() );

		// A valid 32-hex Activity ID with no retained rows keeps the filter active and returns an empty list.
		$_GET  = array( 'activity_id' => $missing );
		$empty = $presenter->activity();
		self::assertFalse( $empty['unavailable'] );
		self::assertNull( $empty['filter_notice'] );
		self::assertSame( array( 'correlation' => $missing ), $empty['filters'] );
		self::assertSame( $missing, $empty['filter_state']['activity_id'] );
		self::assertSame( array(), $empty['items'] );

		// Blank or whitespace-only activity_id is treated as unset without a spurious warning.
		foreach ( array( '', '   ' ) as $blank ) {
			$_GET   = array( 'activity_id' => $blank );
			$unseen = $presenter->activity();
			self::assertNull( $unseen['filter_notice'] );
			self::assertSame( '', $unseen['filter_state']['activity_id'] );
			self::assertCount( 2, $unseen['items'] );
		}

		// Invalid, hostile, or non-scalar activity_id values are cleared with a safe notice and dropped from PRG redirects.
		foreach ( array(
			'not-hex',
			str_repeat( 'a', 31 ),
			str_repeat( 'a', 33 ),
			'<script>alert(1)</script>',
			"' OR 1=1 --",
			$first_ref . "\n",
			array( $first_ref ),
		) as $invalid ) {
			$_GET     = array(
				'activity_id' => $invalid,
				'before'      => 'v1|' . hash( 'sha256', '' ) . '|2026-10-12 17:00:00|activity|1',
			);
			$rejected = $presenter->activity();
			self::assertFalse( $rejected['unavailable'] );
			self::assertSame( array(), $rejected['filters'] );
			self::assertSame( '', $rejected['filter_state']['activity_id'] );
			self::assertFalse( $rejected['has_cursor'] );
			self::assertSame( 'That Activity ID filter was cleared. Enter a 32-character hexadecimal Activity ID.', $rejected['filter_notice'] );
			self::assertArrayNotHasKey( 'activity_id', DeploymentAdminPresenter::validated_activity_list_query() );
		}
		$_GET = array();
	}

	public function test_missing_or_unavailable_activity_store_does_not_fall_back_to_deployment_only_history(): void {
		$database       = new DashboardActivityWpdb();
		$database->rows = array( DashboardActivityWpdb::attempt( 1, 'succeeded' ) );
		$missing        = ( new DeploymentAdminPresenter( attempts: $this->deployment_attempts( $database ) ) )->activity();
		self::assertTrue( $missing['unavailable'] );
		self::assertSame( array(), $missing['items'] );
		self::assertSame( array(), $database->reads );

		unset( $GLOBALS['ran_booster_storage_test_options'][ ActivityStore::VERSION_OPTION ] );
		$unavailable = $this->activity_presenter( $database, schema_version: '0' )->activity();
		self::assertTrue( $unavailable['unavailable'] );
		self::assertSame( array(), $unavailable['items'] );
		self::assertSame( array(), $database->reads );
	}

	public function test_attempt_detail_loads_only_the_requested_attempt(): void {
		$attempt        = DashboardActivityWpdb::attempt( 1, 'succeeded' );
		$database       = new DashboardActivityWpdb();
		$database->rows = array( $attempt, DashboardActivityWpdb::attempt( 2, 'failed' ) );
		$_GET           = array(
			'tab'       => 'troubleshooting',
			'panel'     => 'activity',
			'attempt'   => '1',
			'reference' => $attempt['correlation_id'],
		);
		$data           = $this->dashboard( $this->throwing_secrets(), null, null, $this->deployment_attempts( $database ) )->get_index()['data']['deployment_activity'];

		self::assertFalse( $data['unavailable'] );
		self::assertSame( 1, $data['detail']->get_id() );
		self::assertSame( 'deployed', $data['detail']->get_outcome()?->get_code() );
		self::assertArrayNotHasKey( 'actions', $data );
	}

	public function test_needs_attention_contention_refuses_mutation_until_acknowledged_then_allows_retry(): void {
		$attempt_database        = new AttemptRepositoryDatabase();
		$attempt                 = DashboardActivityWpdb::attempt( 43, 'failed' );
		$attempt['state']        = 'needs_attention';
		$attempt['outcome_code'] = DeploymentOutcome::CODE_INTERRUPTED;
		$attempt_database->rows  = array( $attempt );
		$attempts                = new DeploymentAttemptRepository(
			$attempt_database,
			'wp_ran_booster_deployment_attempts',
			static fn (): DateTimeImmutable => new DateTimeImmutable( '2026-07-27 12:00:00 UTC' ),
			static fn ( int $length ): string => str_repeat( "\x0b", $length ),
			$this->ready_database()
		);
		$plugins                 = $this->createMock( PluginRepository::class );
		$plugins->expects( self::never() )->method( 'from_slug' );
		$themes       = $this->createStub( ThemeRepository::class );
		$updater_lock = $this->createStub( WordPressUpdaterLock::class );
		$coordinator  = new class( $attempts ) extends DeploymentCoordinator {
			public int $calls = 0;

			public function __construct( private DeploymentAttemptRepository $attempts ) {
			}

			public function execute_manual( PackageOperation $command ): array {
				++$this->calls;
				$request  = new DeploymentRequest( (string) $command->repository, $command->credential_id, $command->is_private, (string) $command->branch, (string) $command->package_slug, $command->subdirectory, $command->deployment_policy, 7 );
				$attempt  = $this->attempts->admit_and_claim_manual( $command->operation, $command->package_type, (string) $command->provider_code, (string) $command->provider_repository_id, $request, (string) $command->branch, 'branch', 1 );
				$finished = $this->attempts->finish( $attempt->get_id(), DeploymentOutcome::from_code( DeploymentOutcome::CODE_PREFLIGHT_FAILED ) );

				return array(
					'status'         => 'failed',
					'correlation_id' => $finished->get_correlation_id(),
					'outcome_code'   => (string) $finished->get_outcome()?->get_code(),
				);
			}
		};
		$operations   = new PackageOperationService(
			$plugins,
			$themes,
			$coordinator,
			new PackageRemovalService( $plugins, $themes, $this->createStub( PackageRemovalGateway::class ), null, $updater_lock ),
			$updater_lock
		);
		$dashboard    = $this->dashboard( $this->throwing_secrets(), package_operations: $operations, deployment_attempts: $attempts );
		$request      = array(
			'provider'                            => 'gh',
			'repository'                          => 'owner/example',
			'branch'                              => 'main',
			'package_slug'                        => 'example',
			'provider_repository_id'              => 'R_example',
			'provider_repository_identity_source' => 'manual',
		);

		self::assertFalse( $dashboard->post_package_operation( 'install-plugin', $request ) );
		self::assertSame( 1, $coordinator->calls );
		self::assertSame( 409, $GLOBALS['ran_booster_test_status_header'] );
		self::assertStringContainsString( 'attempt=43', $dashboard->messages[0]['message'] );
		self::assertStringContainsString( 'reference=' . $attempt['correlation_id'], $dashboard->messages[0]['message'] );
		self::assertThat( $attempt_database->rows, self::countOf( 1 ) );

		self::assertFalse( $dashboard->post_package_operation( 'install-plugin', $request ) );
		self::assertSame( 2, $coordinator->calls );
		self::assertThat( $attempt_database->rows, self::countOf( 1 ) );

		$attempts->resolve_needs_attention( 43, $attempt['correlation_id'], 7 );
		self::assertNotNull( $attempt_database->rows[0]['resolved_at'] );
		self::assertSame( '7', $attempt_database->rows[0]['resolved_by'] );

		self::assertFalse( $dashboard->post_package_operation( 'install-plugin', $request ) );
		self::assertSame( 3, $coordinator->calls );
		self::assertSame( array( 'needs_attention', 'failed' ), array_column( $attempt_database->rows, 'state' ) );

		$_GET     = array(
			'tab'       => 'troubleshooting',
			'panel'     => 'activity',
			'attempt'   => '43',
			'reference' => $attempt['correlation_id'],
		);
		$activity = $dashboard->get_index()['data']['deployment_activity'];
		self::assertSame( 43, $activity['detail']->get_id() );
		self::assertSame( $attempt['correlation_id'], $activity['detail']->get_correlation_id() );
		unset( $GLOBALS['ran_booster_test_status_header'] );
	}

	private function activity_presenter(
		DashboardActivityWpdb $database,
		?PluginRepository $plugins = null,
		?ThemeRepository $themes = null,
		string $schema_version = ActivityStore::SCHEMA_VERSION
	): DeploymentAdminPresenter {
		require_once dirname( __DIR__, 2 ) . '/Activity/ActivityWordPressFunctions.php';
		$GLOBALS['ran_booster_activity_options'][ ActivityStore::VERSION_OPTION ] = $schema_version;

		return new DeploymentAdminPresenter(
			attempts: $this->deployment_attempts( $database ),
			plugins: $plugins,
			themes: $themes,
			activity_store: new ActivityStore( $database, 'wp_ran_booster_activity' )
		);
	}

	/**
	 * @param array<string, mixed> $overrides
	 * @return array<string, mixed>
	 */
	private static function activity_row( int $id, array $overrides = array() ): array {
		return array_merge(
			array(
				'id'               => $id,
				'sort_at'          => '2026-10-12 17:00:00',
				'status'           => 'succeeded',
				'provider'         => 'gh',
				'subject_type'     => 'plugin',
				'subject_identity' => 'example/example.php',
				'correlation'      => str_repeat( 'a', 32 ),
			),
			$overrides
		);
	}
}
