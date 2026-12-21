<?php
/**
 * Release batching, fault isolation, branch evidence lazy loading, needs-attention precedence, and add-on row isolation tests.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use RAN\AddOn\ReleaseTracking\NativeReleaseTrackingFacade;
use RAN\Admin\{AdminPackageProjection, DeploymentAdminPresenter, PackagePagePresenter, PackageStatusProjection};
use RAN\Admin\ReleaseManagement\ReleaseManagementDisplay;
use RAN\Deployment\{DeploymentAttempt, DeploymentAttemptRepository, DeploymentOutcome, DeploymentPolicy, DeploymentRequest};
use RAN\{ManagedRepository, Package, PackageSource};
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\Storage\{Database, PluginRepository, ThemeRepository};
use RAN\Tests\Admin\Support\{PackageStatusProjectionTestCase, ProjectionFixturePlugin, StrictBatchReleaseTrackingFacade};
use RAN\Tests\Deployment\AttemptRepositoryDatabase;
use RAN\WordPress\{ManagedReleaseStore, ManagedReleaseTargetRegistrar, WordPressUpdaterLock};
use ReflectionMethod;
use stdClass;

final class PackageStatusExtensionIsolationTest extends PackageStatusProjectionTestCase {

	#[DataProvider( 'package_types' )]
	public function test_release_status_batches_100_and_101_packages_and_retains_facade_bound( string $type ): void {
		$presenter = 'plugin' === $type ? PackagePagePresenter::plugin() : PackagePagePresenter::theme();
		$provider  = $this->provider_row( true, true, true, array() );
		foreach ( array( 100, 101 ) as $count ) {
			$packages    = array();
			$projections = array();
			$base_rows   = array();
			$statuses    = array();
			for ( $i = 1; $i <= $count; ++$i ) {
				$id               = 'plugin' === $type ? sprintf( 'pkg-%03d/pkg-%03d.php', $i, $i ) : sprintf( 'theme-%03d', $i );
				$packages[]       = $this->make_package( $type, $id, sprintf( 'Package %03d', $i ), source: PackageSource::RELEASE_ASSET, source_revision: 3 );
				$projections[]    = new AdminPackageProjection( $type, $id, sprintf( 'Package %03d', $i ), 'gh', 'release_asset', 3, 'manual', 'https://example.test/wp-admin/admin.php?page=' . $presenter->get_page_slug() . '&package=' . rawurlencode( $id ) );
				$base_rows[ $id ] = array( 'name' => sprintf( 'Package %03d', $i ) );
				$statuses[ $id ]  = $this->release_status( $type, $id, channel: 0 === $i % 2 ? 'prerelease' : 'stable', revision: 3 );
			}
			$facade = new StrictBatchReleaseTrackingFacade( $statuses );
			$ext    = $this->release_controls( $facade )->filter_management_rows( $base_rows, $type, $projections );
			self::assertCount( $count, $ext );
			self::assertSame( 100 === $count ? array( 100 ) : array( 100, 1 ), $facade->batch_sizes );
			self::assertSame( 0, $facade->single_status_reads );
			$html = $this->render_index( $presenter, $packages, array( $provider ), array_combine( array( 'items', 'unavailable' ), array( array(), false ) ), $ext, array() );
			self::assertSame( $count, substr_count( $html, 'Version 1.0.0 is installed. No newer eligible release was found.' ) );
			self::assertStringNotContainsString( 'Release status unavailable', $html );
		}

		// NativeReleaseTrackingFacade enforces the 100-identifier cap.
		if ( 'plugin' === $type ) {
			$plugins = $this->createStub( PluginRepository::class );
			$themes  = $this->createStub( ThemeRepository::class );
			$store   = new ManagedReleaseStore();
			$lock    = $this->createStub( WordPressUpdaterLock::class );
			$provs   = new ProviderRegistry();
			$facade  = new NativeReleaseTrackingFacade( $plugins, $themes, $store, new ManagedReleaseTargetRegistrar( $plugins, $themes, $store, $lock, $provs ), $lock, $provs );
			$ids     = array_map( static fn ( int $n ): string => sprintf( 'pkg-%03d/pkg-%03d.php', $n, $n ), range( 1, 101 ) );
			$this->expectException( InvalidArgumentException::class );
			$this->expectExceptionMessage( 'Too many release tracking statuses were requested.' );
			$facade->statuses( 'plugin', $ids );
		}
	}

	#[DataProvider( 'package_types' )]
	public function test_fault_isolation_missing_release_status_unknown_channel_and_lazy_branch_evidence( string $type ): void {
		$presenter  = 'plugin' === $type ? PackagePagePresenter::plugin() : PackagePagePresenter::theme();
		$provider   = $this->provider_row( true, true, true, array() );
		$good_a     = 'plugin' === $type ? 'good-a/good-a.php' : 'good-a';
		$good_b     = 'plugin' === $type ? 'good-b/good-b.php' : 'good-b';
		$throwing   = 'plugin' === $type ? 'broken/broken.php' : 'broken-theme';
		$mismatched = 'plugin' === $type ? 'stale/stale.php' : 'stale-theme';
		$packages   = array();
		$projs      = array();
		$base_rows  = array();
		foreach ( array( $good_a, $good_b, $throwing, $mismatched ) as $id ) {
			$packages[]       = $this->make_package( $type, $id, $id, source: PackageSource::RELEASE_ASSET, source_revision: 3 );
			$projs[]          = new AdminPackageProjection( $type, $id, $id, 'gh', 'release_asset', 3, 'manual', 'https://example.test/wp-admin/admin.php?page=' . $presenter->get_page_slug() . '&package=' . rawurlencode( $id ) );
			$base_rows[ $id ] = array( 'name' => $id );
		}
		$facade = new StrictBatchReleaseTrackingFacade(
			array(
				$good_a     => $this->release_status( $type, $good_a, channel: 'stable', revision: 3 ),
				$good_b     => $this->release_status( $type, $good_b, channel: 'prerelease', revision: 3 ),
				$mismatched => $this->release_status( $type, $mismatched, source: 'branch', channel: 'stable', revision: 3 ),
			),
			throwing_identifiers: array( $throwing )
		);
		$ext    = $this->release_controls( $facade )->filter_management_rows( $base_rows, $type, $projs );
		self::assertSame( array( 'stable', 'prerelease', 'Release status unavailable', 'Release status unavailable' ), array( $ext[ $good_a ]['channel'] ?? null, $ext[ $good_b ]['channel'] ?? null, $ext[ $throwing ]['badges'][0]['label'] ?? null, $ext[ $mismatched ]['badges'][0]['label'] ?? null ) );
		$html = $this->render_index( $presenter, $packages, array( $provider ), array_combine( array( 'items', 'unavailable' ), array( array(), false ) ), $ext, array() );
		self::assertSame( 2, substr_count( $html, 'Release status unavailable' ) );
		self::assertStringNotContainsString( 'Installed package is current', $html );

		if ( 'plugin' !== $type ) {
			return;
		}
		// ReleaseManagementDisplay::present_management isolates throwing rows; missing status never appears current; unknown channel rejected.
		$display = new ReleaseManagementDisplay();
		$p_ok    = new AdminPackageProjection( 'plugin', 'h/h.php', 'H', 'gh', 'release_asset', 1, 'manual', 'https://example.test/' );
		$p_bad   = new AdminPackageProjection( 'plugin', 'b/b.php', 'B', 'gh', 'release_asset', 1, 'manual', 'https://example.test/' );
		$pres    = $display->present_management( array( 'h/h.php' => array_combine( array( 'badges', 'status' ), array( array(), '' ) ), 'b/b.php' => array_combine( array( 'badges', 'status' ), array( array(), new stdClass() ) ) ), 'plugin', array( $p_ok, $p_bad ), array( 'h/h.php' => $this->release_status( 'plugin', 'h/h.php', revision: 1 ), 'b/b.php' => $this->release_status( 'plugin', 'b/b.php', revision: 1 ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- Compact fixture.
		self::assertSame( 'stable', $pres['h/h.php']['channel'] ?? null );
		self::assertSame( 'Release status unavailable', $pres['b/b.php']['badges'][0]['label'] ?? null );

		$manual = $this->make_package( 'plugin', 'm/m.php', 'M', source: PackageSource::RELEASE_ASSET );
		$row    = PackageStatusProjection::list_row( $manual, $presenter, $provider, array(), array(), array(), array(), false, false, false, null, null, array(), true );
		self::assertSame( 'Release status unavailable', $row['prominent_status']['label'] ?? null );
		try {
			( new ReflectionMethod( $presenter, 'normalize_extension_rows' ) )->invoke( $presenter, array( 'h/h.php' => array_combine( array( 'badges', 'status', 'channel' ), array( array(), 'ok', 'nightly' ) ) ), array( 'h/h.php' => $p_ok ), array( 'h/h.php' => array_combine( array( 'badges', 'status' ), array( array(), '' ) ) ) );
			self::fail( 'Unknown release channel must throw.' );
		} catch ( LogicException $e ) {
			self::assertSame( 'Package management channel must be a known release track.', $e->getMessage() );
		}

		// Branch evidence loader runs ONLY for filtered branch packages.
		$queried = array();
		$loader  = static function ( Package $p ) use ( &$queried ): array {
			$queried[] = (string) $p->get_identifier();
			return array_combine( array( 'outcome', 'checked_at' ), array( 'verified', '2026-11-29T16:12:03Z' ) );
		};
		$all     = array( $this->make_package( 'plugin', 'a/a.php', 'Alpha Branch' ), $this->make_package( 'plugin', 'b/b.php', 'Beta Branch' ), $this->make_package( 'plugin', 'g/g.php', 'Gamma Rel', source: PackageSource::RELEASE_ASSET ) );
		$empty_f = array_fill_keys( array( 'search', 'provider', 'source', 'policy', 'attention' ), '' );
		$presenter->index( $all, array( $provider ), array_replace( $empty_f, array( 'source' => 'release_asset' ) ), new DeploymentAdminPresenter(), array(), $loader );
		self::assertSame( array(), $queried );
		$filtered = $presenter->index( $all, array( $provider ), array_replace( $empty_f, array( 'search' => 'Alpha' ) ), new DeploymentAdminPresenter(), array(), $loader );
		self::assertSame( array( 'a/a.php' ), $queried );
		self::assertSame( '2026-11-29T16:12:03Z', $filtered['package_rows']['a/a.php']['branch_check']['checked_at_datetime'] ?? null );
	}

	public function test_needs_attention_precedence_and_malformed_addon_isolation(): void {
		require_once dirname( __DIR__ ) . '/Deployment/AttemptRepositoryDatabase.php';
		$db                                     = new AttemptRepositoryDatabase();
		$token                                  = 'gh:R_alpha:11111111-1111-4111-8111-111111111111';
		$db->management['alpha/alpha.php']      = $token;
		$db->management_rows['alpha/alpha.php'] = array_combine( array( 'provider', 'provider_repository_id', 'repository', 'branch', 'private', 'credential_id', 'subdirectory', 'deployment_policy', 'source', 'source_revision' ), array( 'gh', 'R_alpha', 'org/alpha', 'main', 1, 'cred-ok', null, DeploymentPolicy::AUTOMATIC->value, 'branch', 1 ) );
		$byte                                   = 1;
		$attempts                               = new DeploymentAttemptRepository(
			$db,
			'wp_ran_booster_deployment_attempts',
			static fn (): \DateTimeImmutable => new \DateTimeImmutable( '2026-07-19 00:00:00 UTC' ),
			static function ( int $len ) use ( &$byte ): string {
				return str_repeat( chr( $byte++ ), $len );
			},
			$this->createStub( Database::class ),
			configured_max_attempt_rows: 200
		);
		$req                                    = new DeploymentRequest( 'org/alpha', 'cred-ok', true, 'main', 'alpha', null, DeploymentPolicy::AUTOMATIC, 1, null, 'alpha/alpha.php', $token );
		$target                                 = array_combine( array( 'operation', 'package_type', 'provider_repository_id', 'requested_ref', 'package_source', 'package_source_revision', 'request' ), array( 'update', 'plugin', 'R_alpha', str_repeat( 'a', 40 ), 'branch', 1, $req ) );
		$first                                  = $attempts->admit_webhook_batch( 'gh', 'd-1', hash( 'sha256', 'd-1' ), array( $target ) )[0];
		$attempts->admit_webhook_batch( 'gh', 'd-2', hash( 'sha256', 'd-2' ), array( $target ) );
		self::assertSame( $first->get_id(), $attempts->claim_next()?->get_id() );
		$attention = $attempts->finish( $first->get_id(), DeploymentOutcome::from_code( DeploymentOutcome::CODE_RESTORATION_UNCERTAIN ) );

		$pkg = new ProjectionFixturePlugin( 'alpha/alpha.php', 'Alpha', '1.0.0', false );
		$pkg->set_source( PackageSource::BRANCH, 1 );
		$pkg->set_deployment_policy( DeploymentPolicy::AUTOMATIC );
		$pkg->set_repository( new ManagedRepository( 'gh', 'org/alpha', 'R_alpha', 'main', true, 'cred-ok' ) );
		$pkg->set_adoption_token( $token );
		$provider = $this->provider_row( true, true, true, array( $this->cred_profile( 'cred-ok', 'Valid' ) ) );
		$summary  = $attempts->package_activity_summaries( 'plugin', array( 'alpha/alpha.php' => array_combine( array( 'slug', 'adoption_token' ), array( 'alpha', $token ) ) ) )['alpha/alpha.php'];
		$reinst   = PackageStatusProjection::reinstall_eligibility( $pkg, $provider, $summary['latest'] );
		$row      = PackageStatusProjection::list_row( $pkg, PackagePagePresenter::plugin(), $provider, array(), $summary, array(), array(), false, false, false, null, null, array(), true );
		$qs       = 'attempt=' . $attention->get_id() . '&reference=' . $attention->get_correlation_id();
		self::assertTrue( $reinst['needs_attention'] );
		self::assertSame( array( 'Needs attention', true, true ), array( $row['prominent_status']['label'] ?? null, $row['reinstall_needs_attention'], $row['reinstall_disabled'] ) );
		self::assertStringContainsString( str_replace( '&', '&amp;', $qs ), (string) $row['status_line'] );
		$edit = PackagePagePresenter::plugin()->edit( $pkg, array_combine( array( 'default_provider', 'providers' ), array( 'gh', array( $provider ) ) ), null, 'branch', false, $attempts )['package_edit_projection'];
		self::assertTrue( $edit['can_save_package_settings'] );
		self::assertTrue( $edit['reinstall_eligibility']['needs_attention'] );
		$attempts->resolve_needs_attention( $attention->get_id(), $attention->get_correlation_id(), 7 );
		self::assertFalse( PackageStatusProjection::reinstall_eligibility( $pkg, $provider, $attempts->package_activity_summary( 'plugin', 'alpha', $token )['latest'] )['needs_attention'] );

		// Core failure/working-copy/paused status lines override third-party add-on rows.
		$addon = array_combine( array( 'badges', 'status' ), array( array( array_combine( array( 'label', 'tone' ), array( 'Add-on error', 'error' ) ) ), 'Third-party override.' ) );
		foreach ( array(
			array( 'needs_attention', false, false, 'awaiting operator review' ),
			array( 'failed', false, false, 'The latest branch deployment failed.' ),
			array( null, true, false, 'Working copy: Booster never overwrites these files. Updates are off.' ),
			array( null, false, true, 'Updates are paused by a' ),
		) as list( $state, $wc, $paused, $substr ) ) {
			$act = null === $state ? array() : array_combine( array( 'latest', 'last_successful' ), array( DeploymentAttempt::from_database( array_combine( array( 'id', 'correlation_id', 'source', 'operation', 'package_type', 'package_slug', 'package_source', 'package_source_revision', 'release_identity', 'provider', 'provider_repository_id', 'requested_ref', 'resolved_ref', 'delivery_id', 'delivery_digest', 'state', 'mutation_started_at', 'outcome_code', 'request_json', 'created_at', 'finished_at', 'resolved_at', 'resolved_by' ), array( 7, str_repeat( 'b', 32 ), 'manual', 'update', 'plugin', 'beta', 'branch', 1, null, 'gh', 'R_beta', 'main', null, null, null, $state, '2026-10-01 12:00:00', 'needs_attention' === $state ? DeploymentOutcome::CODE_RESTORATION_UNCERTAIN : DeploymentOutcome::CODE_PROVIDER_UNAVAILABLE, '{"repository":"acme/beta","credential_id":null,"private":false,"configured_branch":"main","package_slug":"beta","subdirectory":null,"deployment_policy":"manual","initiating_user_id":1,"maximum_artifact_bytes":52428800}', '2026-10-01 12:00:00', '2026-10-01 12:00:05', null, null ) ) ), null ) );
			$r   = PackageStatusProjection::list_row( $this->make_package( 'plugin', 'beta/beta.php', 'Beta' ), PackagePagePresenter::plugin(), $provider, array(), $act, $addon, array(), $paused, false, $wc, null, null, array(), true );
			self::assertStringContainsString( $substr, (string) $r['status_line'] );
			self::assertStringNotContainsString( 'Third-party override.', (string) $r['status_line'] );
		}

		// Malformed add-on row/action is isolated without dropping Core release status/actions or Core release failure precedence.
		$rel_pkg = $this->make_package( 'plugin', 'rel/rel.php', 'Rel', source: PackageSource::RELEASE_ASSET, source_revision: 3 );
		$br_pkg  = $this->make_package( 'plugin', 'br/br.php', 'Br' );
		$ctrl    = $this->release_controls( new StrictBatchReleaseTrackingFacade( array( 'rel/rel.php' => $this->release_status( 'plugin', 'rel/rel.php', update_available: true ) ) ) );
		$idx     = $this->run_filtered_plugin_index(
			array( $rel_pkg, $br_pkg ),
			array(
				static function ( array $rows ): array {
					$rows['rel/rel.php'] = 'corrupted';
					return $rows;
				},
				array( $ctrl, 'filter_management_rows' ),
				static function ( array $rows ): array {
					$rows['rel/rel.php']['badges'][] = array_combine( array( 'label', 'tone' ), array( 'Bad', 'not-a-tone' ) );
					$rows['rel/rel.php']['badges'][] = array_combine( array( 'label', 'tone' ), array( 'Note', 'info' ) );
					$rows['rel/rel.php']['status']   = 'Override.';
					$rows['rel/rel.php']['channel']  = 'prerelease';
					$rows['br/br.php']               = array_combine( array( 'badges', 'status' ), array( array( array_combine( array( 'label', 'tone' ), array( 'Bad', 'not-a-tone' ) ) ), '' ) );
					$rows['rogue/rogue.php']         = array_combine( array( 'badges', 'status' ), array( array(), 'Rogue.' ) );
					return $rows;
				},
			),
			array(
				array( $ctrl, 'filter_management_actions' ),
				static function ( array $actions ): array {
					$actions['bad:broken'] = array_combine( array( 'label', 'type' ), array( '', 'invalid' ) );
					return $actions;
				},
			)
		);
		self::assertSame( array( 'You have version 1.0.0. An update to version 1.1.0 is available.', 'stable', false ), array( $idx['package_extension_rows']['rel/rel.php']['status'] ?? null, $idx['package_extension_rows']['rel/rel.php']['channel'] ?? null, $idx['package_extension_rows']['rel/rel.php']['core_release_error'] ?? true ) );
		self::assertArrayNotHasKey( 'rogue/rogue.php', $idx['package_extension_rows'] );
		self::assertArrayHasKey( 'ran-booster-release:native-update', $idx['package_extension_actions']['rel/rel.php'] ?? array() );
		self::assertArrayNotHasKey( 'bad:broken', $idx['package_extension_actions']['rel/rel.php'] ?? array() );

		// Core release failure preserves Advanced link despite early/late add-on status overrides.
		$fail_ctrl = $this->release_controls( new StrictBatchReleaseTrackingFacade( array( 'rel/rel.php' => $this->release_status( 'plugin', 'rel/rel.php', failure_code: 'no_matching_release' ) ) ) );
		$fail_idx  = $this->run_filtered_plugin_index(
			array( $rel_pkg ),
			array(
				static fn ( array $r ): array => array_replace_recursive( $r, array( 'rel/rel.php' => array( 'status' => 'Early override.' ) ) ),
				array( $fail_ctrl, 'filter_management_rows' ),
				static fn ( array $r ): array => array_replace_recursive( $r, array( 'rel/rel.php' => array( 'status' => 'Late override.' ) ) ),
			)
		);
		$fail_ext  = $fail_idx['package_extension_rows']['rel/rel.php'] ?? array();
		self::assertTrue( $fail_ext['core_release_error'] ?? false );
		$fail_row = PackageStatusProjection::list_row( $rel_pkg, PackagePagePresenter::plugin(), $provider, array(), array(), $fail_ext, array(), false, false, false, null, null, array(), true );
		self::assertStringContainsString( 'ran_booster_open_advanced=1#ran-booster-advanced-source-settings', (string) $fail_row['status_line'] );
		self::assertStringNotContainsString( 'Late override.', (string) $fail_row['status_line'] );
	}

	/**
	 * @param list<Package>  $packages
	 * @param list<callable> $row_filters
	 * @param list<callable> $action_filters
	 * @return array<string, mixed>
	 */
	private function run_filtered_plugin_index( array $packages, array $row_filters, array $action_filters = array() ): array {
		$prev_rows    = $GLOBALS['ran_booster_documentation_test_filters']['ran_booster_admin_package_management_rows'] ?? null;
		$prev_actions = $GLOBALS['ran_booster_documentation_test_filters']['ran_booster_admin_package_management_actions'] ?? null;
		$GLOBALS['ran_booster_documentation_test_filters']['ran_booster_admin_package_management_rows'] = $row_filters;
		if ( array() !== $action_filters ) {
			$GLOBALS['ran_booster_documentation_test_filters']['ran_booster_admin_package_management_actions'] = $action_filters;
		}
		try {
			return PackagePagePresenter::plugin()->index( $packages, array(), array_fill_keys( array( 'search', 'provider', 'source', 'policy', 'attention' ), '' ), new DeploymentAdminPresenter( attempts: new DeploymentAttemptRepository( new AttemptRepositoryDatabase() ) ) );
		} finally {
			if ( null === $prev_rows ) {
				unset( $GLOBALS['ran_booster_documentation_test_filters']['ran_booster_admin_package_management_rows'] );
			} else {
				$GLOBALS['ran_booster_documentation_test_filters']['ran_booster_admin_package_management_rows'] = $prev_rows;
			}
			if ( null === $prev_actions ) {
				unset( $GLOBALS['ran_booster_documentation_test_filters']['ran_booster_admin_package_management_actions'] );
			} else {
				$GLOBALS['ran_booster_documentation_test_filters']['ran_booster_admin_package_management_actions'] = $prev_actions;
			}
		}
	}
}
