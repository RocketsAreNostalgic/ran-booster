<?php
/**
 * Dashboard package recovery routing, eligibility checks, unregistered records, storage failures, and malformed navigation tests.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin\DashboardRouting;

use PHPUnit\Framework\Attributes\DataProvider;
use RAN\Admin\PackageAdminController;
use RAN\Deployment\DeploymentAttemptRepository;
use RAN\PackageRemoval\{PackageRemovalGateway, PackageRemovalService};
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\Secrets\SecretsFile;
use RAN\Storage\{Database, PackageStorageFailure, PluginNotFound, PluginRepository, ThemeNotFound, ThemeRepository};
use RAN\Tests\Deployment\AttemptRepositoryDatabase;
use RAN\Tests\RepositoryProvider\Support\ShippedSecretPolicyCatalog;
use RAN\WordPress\WordPressUpdaterLock;

final class DashboardPackageHooksAndRecoveryTest extends DashboardIndexRoutingTestCase {

	#[DataProvider( 'package_type_provider' )]
	public function test_unidentified_healthy_and_missing_provider_recovery_and_edit_boundaries( string $type ): void {
		$GLOBALS['ran_booster_test_capabilities'][ 'update_' . $type . 's' ] = true;
		$id = 'plugin' === $type ? 'example/example.php' : 'example-theme';

		// Unidentified recovery=1 never reads inventory or exposes unrelated targets.
		$_GET   = array( 'recovery' => '1' );
		$p_none = $this->createMock( PluginRepository::class );
		$t_none = $this->createMock( ThemeRepository::class );
		$p_none->expects( self::never() )->method( 'all_booster_plugins' );
		$p_none->expects( self::never() )->method( 'booster_plugin_from_file' );
		$t_none->expects( self::never() )->method( 'all_booster_themes' );
		$t_none->expects( self::never() )->method( 'booster_theme_from_stylesheet' );
		$unid = 'plugin' === $type ? $this->dashboard( $this->throwing_secrets(), plugins: $p_none, themes: $t_none )->get_plugins() : $this->dashboard( $this->throwing_secrets(), plugins: $p_none, themes: $t_none )->get_themes();
		self::assertSame( array( 'packages/recovery', 'unknown', '', null ), array( $unid['view'], $unid['data']['recovery_state'], $unid['data']['recovery_identifier'], $unid['data']['recovery_confirmation'] ) );
		self::assertArrayNotHasKey( 'recovery_targets', $unid['data'] );

		// Healthy direct recovery target returns healthy without removal confirmation.
		$pkg  = $this->managed_package( $id, 'Healthy', 'repo', provider: 'temporarily-offline' );
		$p_ok = $this->createMock( PluginRepository::class );
		$t_ok = $this->createMock( ThemeRepository::class );
		$p_ok->expects( self::never() )->method( 'all_booster_plugins' );
		$t_ok->expects( self::never() )->method( 'all_booster_themes' );
		$p_ok->method( 'booster_plugin_from_file' )->willReturn( $pkg );
		$t_ok->method( 'booster_theme_from_stylesheet' )->willReturn( $pkg );
		$gateway = $this->createStub( PackageRemovalGateway::class );
		$gateway->method( 'installed_targets' )->willReturn( array( $id => 'Healthy' ) );
		$removals = new PackageRemovalService( $p_ok, $t_ok, $gateway, null, $this->createStub( WordPressUpdaterLock::class ) );
		$_GET     = array_combine( array( 'recovery', 'recovery_target' ), array( '1', $id ) );
		$dash     = $this->dashboard( $this->throwing_secrets(), plugins: $p_ok, themes: $t_ok, providers: new ProviderRegistry( array() ), removals: $removals );
		$healthy  = 'plugin' === $type ? $dash->get_plugins() : $dash->get_themes();
		self::assertSame( array( 'packages/recovery', 'healthy', $id, null ), array( $healthy['view'], $healthy['data']['recovery_state'], $healthy['data']['recovery_identifier'], $healthy['data']['recovery_confirmation'] ) );
		self::assertSame( array(), $dash->messages );

		// Missing provider still renders ordinary edit view with saved identity.
		$_GET = array( 'package' => $id );
		$edit = 'plugin' === $type ? $dash->get_plugins() : $dash->get_themes();
		self::assertSame( array( 'packages/edit', 'temporarily-offline', false ), array( $edit['view'], $edit['data']['package_provider_settings']['default_provider'], $edit['data']['package_provider_settings']['providers'][0]['available'] ) );
	}

	/** @return list<array{string, bool}> */
	public static function package_storage_read_provider(): array {
		return array( array( 'plugin', false ), array( 'plugin', true ), array( 'theme', false ), array( 'theme', true ) );
	}

	#[DataProvider( 'package_storage_read_provider' )]
	public function test_storage_failures_block_safely_and_presentation_validation_propagates( string $type, bool $detail ): void {
		// Invalid storage & general storage failures retain detail identity as blocked and never leak canary or offer removal on index.
		$_GET     = $detail ? array( 'package' => 'upstream-provider-canary' ) : array();
		$bad_dash = $this->dashboard( new SecretsFile( '/path/that/does/not/exist.php', array(), ShippedSecretPolicyCatalog::create() ), plugins: new FailingDashboardPluginRepository(), themes: new FailingDashboardThemeRepository() );
		$bad_res  = 'plugin' === $type ? $bad_dash->get_plugins() : $bad_dash->get_themes();
		if ( $detail ) {
			self::assertSame( array( 'packages/recovery', 'upstream-provider-canary', 'blocked', null ), array( $bad_res['view'], $bad_res['data']['recovery_identifier'], $bad_res['data']['recovery_state'], $bad_res['data']['recovery_confirmation'] ) );
		} else {
			self::assertSame( array( 'packages/index', array(), true, false ), array( $bad_res['view'], $bad_res['data']['packages'], $bad_res['data']['package_list_unavailable'], $bad_res['data']['management_removal_help'] ?? false ) );
			self::assertStringNotContainsString( 'upstream-provider-canary', $bad_dash->messages[0]['message'] );
		}

		foreach ( array( PackageStorageFailure::query_failed(), PackageStorageFailure::unsupported_database(), PackageStorageFailure::duplicate_package_rows() ) as $failure ) {
			$_GET = $detail ? array( 'package' => 'corrupt' ) : array();
			$p    = $this->createMock( PluginRepository::class );
			$t    = $this->createMock( ThemeRepository::class );
			$p->expects( 'plugin' === $type ? self::once() : self::never() )->method( $detail ? 'booster_plugin_from_file' : 'all_booster_plugins' )->willThrowException( $failure );
			$t->expects( 'theme' === $type ? self::once() : self::never() )->method( $detail ? 'booster_theme_from_stylesheet' : 'all_booster_themes' )->willThrowException( $failure );
			$d = $this->dashboard( $this->throwing_secrets(), plugins: $p, themes: $t );
			$r = 'plugin' === $type ? $d->get_plugins() : $d->get_themes();
			self::assertSame( $detail ? 'packages/recovery' : 'packages/index', $r['view'] );
			self::assertSame( $detail ? 'blocked' : true, $detail ? $r['data']['recovery_state'] : $r['data']['package_list_unavailable'] );
			if ( ! $detail ) {
				self::assertFalse( $r['data']['management_removal_help'] ?? false );
			}
		}

		// Presentation-only validation failure propagates instead of turning into a saved-settings failure.
		$_GET   = $detail ? array( 'package' => 'example' ) : array();
		$pkg    = $this->managed_package( 'example', 'Example', 'repo' );
		$p_pres = $this->createStub( PluginRepository::class );
		$t_pres = $this->createStub( ThemeRepository::class );
		$p_pres->method( $detail ? 'booster_plugin_from_file' : 'all_booster_plugins' )->willReturn( $detail ? $pkg : array( $pkg ) );
		$t_pres->method( $detail ? 'booster_theme_from_stylesheet' : 'all_booster_themes' )->willReturn( $detail ? $pkg : array( $pkg ) );
		$failure = new \InvalidArgumentException( 'Presentation-only validation failure.' );
		$secrets = $this->createMock( SecretsFile::class );
		$secrets->expects( self::once() )->method( 'credential_profiles' )->willThrowException( $failure );
		$pres_dash = $this->dashboard( $secrets, plugins: $p_pres, themes: $t_pres, provider_credentials: true );
		try {
			'plugin' === $type ? $pres_dash->get_plugins() : $pres_dash->get_themes();
			self::fail( 'Presentation validation must propagate.' );
		} catch ( \InvalidArgumentException $actual ) {
			self::assertSame( $failure, $actual );
			self::assertSame( array(), $pres_dash->messages );
		}
	}

	#[DataProvider( 'package_type_provider' )]
	public function test_invalid_saved_settings_verify_eligibility_and_block_on_active_deployments( string $type ): void {
		$GLOBALS['ran_booster_test_capabilities'][ 'update_' . $type . 's' ] = true;
		$id     = 'plugin' === $type ? 'example/example.php' : 'example-theme';
		$record = array_combine( array( 'id', 'package', 'type', 'adoption_token', 'source', 'digest' ), array( '42', $id, 'plugin' === $type ? 1 : 2, 'lifetime-token', 'branch', 'record-digest' ) );

		foreach ( array( array( 'package' => $id ), array_combine( array( 'recovery', 'recovery_target' ), array( '1', $id ) ) ) as $query ) {
			foreach ( array( false, true ) as $blocked ) {
				$_GET    = $query;
				$plugins = $this->createMock( PluginRepository::class );
				$themes  = $this->createMock( ThemeRepository::class );
				$plugins->expects( self::never() )->method( 'all_booster_plugins' );
				$themes->expects( self::never() )->method( 'all_booster_themes' );
				$plugins->expects( self::never() )->method( 'recover_unlink' );
				$themes->expects( self::never() )->method( 'recover_unlink' );
				$repo = 'plugin' === $type ? $plugins : $themes;
				$repo->expects( self::once() )->method( 'plugin' === $type ? 'booster_plugin_from_file' : 'booster_theme_from_stylesheet' )->with( $id )->willThrowException( new \InvalidArgumentException( 'The managed package source revision is invalid.' ) );
				$repo->expects( self::once() )->method( 'recovery_record' )->with( $id )->willReturn( $record );
				$gateway = $this->createMock( PackageRemovalGateway::class );
				$gateway->method( 'installed_targets' )->with( $type )->willReturn( array_combine( array( $id, 'unrelated/other.php' ), array( 'Installed package', 'Unrelated' ) ) );
				$gateway->expects( self::once() )->method( 'installed_fingerprint' )->with( $type, $id )->willReturn( 'installed-digest' );
				$attempt_db = new AttemptRepositoryDatabase();
				if ( $blocked ) {
					$attempt                 = DashboardActivityWpdb::attempt( 1, 'running' );
					$attempt['package_type'] = $type;
					$attempt['outcome_code'] = null;
					$attempt['finished_at']  = null;
					$attempt_db->rows        = array( $attempt );
				}
				$attempts = new DeploymentAttemptRepository( $attempt_db, 'wp_ran_booster_attempts', database_lifecycle: $this->createStub( Database::class ) );
				$lock     = $this->createMock( WordPressUpdaterLock::class );
				$lock->expects( self::never() )->method( 'acquire' );
				$dash = $this->dashboard( $this->throwing_secrets(), plugins: $plugins, themes: $themes, removals: new PackageRemovalService( $plugins, $themes, $gateway, $attempts, $lock ) );
				$res  = 'plugin' === $type ? $dash->get_plugins() : $dash->get_themes();

				self::assertSame( array( 'packages/recovery', $blocked ? 'blocked' : 'damaged', $id, 'Installed package' ), array( $res['view'], $res['data']['recovery_state'], $res['data']['recovery_identifier'], $res['data']['recovery_name'] ) );
				self::assertSame( $blocked ? null : array_replace( $record, array( 'installed_digest' => 'installed-digest' ) ), $res['data']['recovery_confirmation'] );
				self::assertArrayNotHasKey( 'recovery_targets', $res['data'] );
				self::assertNotEmpty( array_filter( $attempt_db->queries, static fn ( string $q ): bool => str_contains( $q, "state IN ('queued','running')" ) ) );
			}
		}
	}

	#[DataProvider( 'package_type_provider' )]
	public function test_unregistered_records_signed_unlink_notices_and_malformed_navigation( string $type ): void {
		$GLOBALS['ran_booster_test_capabilities'][ 'update_' . $type . 's' ] = true;
		$id     = 'plugin' === $type ? 'broken-plugin/broken-plugin.php' : 'broken-theme';
		$slug   = 'plugin' === $type ? 'broken-plugin' : 'broken-theme';
		$record = array_combine( array( 'id', 'package', 'type', 'adoption_token', 'source', 'digest' ), array( '42', $id, 'plugin' === $type ? 1 : 2, 'gh:repo-42:11111111-1111-4111-8111-111111111111', 'release_asset', str_repeat( 'a', 64 ) ) );

		// Index projects unavailable_packages alongside healthy rows.
		$_GET    = array();
		$plugins = $this->createStub( PluginRepository::class );
		$themes  = $this->createStub( ThemeRepository::class );
		$repo    = 'plugin' === $type ? $plugins : $themes;
		$repo->method( 'plugin' === $type ? 'all_booster_plugins' : 'all_booster_themes' )->willReturn( array() );
		$repo->method( 'unavailable_managed_records' )->willReturn( array( array_combine( array( 'identifier', 'repository', 'provider', 'source' ), array( $id, 'org/broken', 'gh', 'release_asset' ) ) ) );
		$idx = 'plugin' === $type ? $this->dashboard( $this->throwing_secrets(), plugins: $plugins, themes: $themes )->get_plugins() : $this->dashboard( $this->throwing_secrets(), plugins: $plugins, themes: $themes )->get_themes();
		self::assertSame( $id, $idx['data']['unavailable_packages'][0]['identifier'] );

		// Direct ?package and ?recovery_target route unregistered rows to recovery with folder_absent status.
		foreach ( array( array( 'package' => $id ), array_combine( array( 'recovery', 'recovery_target' ), array( '1', $id ) ) ) as $query ) {
			foreach ( array( true, false ) as $folder_absent ) {
				$_GET   = $query;
				$p_mock = $this->createMock( PluginRepository::class );
				$t_mock = $this->createMock( ThemeRepository::class );
				$r_mock = 'plugin' === $type ? $p_mock : $t_mock;
				$r_mock->expects( self::once() )->method( 'plugin' === $type ? 'booster_plugin_from_file' : 'booster_theme_from_stylesheet' )->with( $id )->willThrowException( 'plugin' === $type ? new PluginNotFound( 'Missing.' ) : new ThemeNotFound( 'Missing.' ) );
				$r_mock->expects( self::once() )->method( 'has_management_record' )->with( $id )->willReturn( true );
				$r_mock->expects( self::once() )->method( 'recovery_record' )->with( $id )->willReturn( $record );
				$gw = $this->createMock( PackageRemovalGateway::class );
				$gw->method( 'installed_targets' )->willReturn( array() );
				$gw->expects( self::once() )->method( 'deletion_postcondition' )->with( $type, $id, true )->willReturn( static fn (): bool => $folder_absent );
				$rem = new PackageRemovalService( $p_mock, $t_mock, $gw, new DeploymentAttemptRepository( new AttemptRepositoryDatabase(), 'wp_ran_booster_attempts', database_lifecycle: $this->createStub( Database::class ) ), $this->createStub( WordPressUpdaterLock::class ) );
				$res = 'plugin' === $type ? $this->dashboard( $this->throwing_secrets(), plugins: $p_mock, themes: $t_mock, removals: $rem )->get_plugins() : $this->dashboard( $this->throwing_secrets(), plugins: $p_mock, themes: $t_mock, removals: $rem )->get_themes();
				self::assertSame( array( 'packages/recovery', 'unregistered', $id, $slug, null ), array( $res['view'], $res['data']['recovery_state'], $res['data']['recovery_identifier'], $res['data']['recovery_name'], $res['data']['recovery_blocker'] ) );
				self::assertSame( array_replace( $record, array( 'folder_absent' => $folder_absent ) ), $res['data']['recovery_confirmation'] );
			}
		}

		// Signed unlink-absent / unlink-on-disk copy + forged nonce rejection.
		foreach ( array(
			'unlink-absent'  => array( 'success', 'package_unlink_absent', 'Booster stopped managing ' . $slug . '. You can install it again.' ),
			'unlink-on-disk' => array( 'warning', 'package_unlink_on_disk', 'Booster stopped managing ' . $slug . ' without deleting files. Remove its folder from disk before reinstalling.' ),
		) as $op => list( $m_type, $fb, $msg ) ) {
			$_GET = array_combine( array( 'ran_booster_result', 'ran_booster_package', '_ran_booster_notice_nonce' ), array( $op, $id, wp_create_nonce( 'ran-booster-package-success|' . $type . '|' . $op . '|' . $id ) ) );
			$d    = $this->dashboard( $this->throwing_secrets() );
			self::assertSame( array_combine( array( 'operation', 'identifier' ), array( $op, $id ) ), ( new PackageAdminController() )->add_success_notice( $d, $type ) );
			self::assertSame( array( $m_type, $fb, $msg ), array( $d->messages[0]['type'], $d->messages[0]['feedback'], $d->messages[0]['message'] ) );
			$_GET['_ran_booster_notice_nonce'] = 'forged';
			$forged                            = $this->dashboard( $this->throwing_secrets() );
			self::assertNull( ( new PackageAdminController() )->add_success_notice( $forged, $type ) );
			self::assertSame( array(), $forged->messages );
		}

		// Malformed ?package= keeps healthy list without management removal help.
		foreach ( array( '', array( 'corrupt' ), str_repeat( 'x', 256 ) ) as $bad_id ) {
			$_GET = array( 'package' => $bad_id );
			$p    = $this->createMock( PluginRepository::class );
			$t    = $this->createMock( ThemeRepository::class );
			$p->expects( self::never() )->method( 'booster_plugin_from_file' );
			$t->expects( self::never() )->method( 'booster_theme_from_stylesheet' );
			$p->expects( 'plugin' === $type ? self::once() : self::never() )->method( 'all_booster_plugins' )->willReturn( array() );
			$t->expects( 'theme' === $type ? self::once() : self::never() )->method( 'all_booster_themes' )->willReturn( array() );
			$d = $this->dashboard( $this->throwing_secrets(), plugins: $p, themes: $t );
			$r = 'plugin' === $type ? $d->get_plugins() : $d->get_themes();
			self::assertSame( 'packages/index', $r['view'] );
			self::assertArrayNotHasKey( 'management_removal_help', $r['data'] );
			$package_view      = $r['data']['package_view'];
			$packages          = $r['data']['packages'];
			$package_providers = $r['data']['package_providers'];
			ob_start();
			require dirname( __DIR__, 3 ) . '/views/packages/index.php';
			$html = (string) ob_get_clean();
			self::assertStringNotContainsString( 'recovery=1', $html );
			self::assertStringNotContainsString( 'Review management removal', $html );
		}
	}
}
